<?php

namespace App\Actions\Crm;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\EntityStates\AssignPipelineAction;
use App\Exceptions\ApiErrorException;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Support\Company\CompanyQueryScope;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * Konversi prospek CRM menjadi pelanggan (+ peluang), T2C-PR2 (#999).
 *
 * Satu transaksi di bawah kunci baris lead. Lead yang sudah dikonversi atau didiskualifikasi
 * ditolak 422 sebelum ada efek samping apa pun.
 *
 * Pelanggan: memakai `existing_customer_id` bila diberikan (harus satu cabang dengan lead),
 * atau membuat pelanggan baru. `customers.email` wajib dan unik di dalam satu perusahaan, sehingga pembuatan baru
 * memerlukan email lead dan menolak email yang sudah dipakai pelanggan lain di perusahaan yang sama.
 */
class ConvertLeadAction
{
    private const OPPORTUNITY_PREFIX = 'OPP';

    private const OPPORTUNITY_PROBABILITY = 20;

    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly AssignPipelineAction $assignPipeline,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  Sudah tervalidasi (ConvertCrmLeadRequest).
     */
    public function execute(CrmLead $lead, array $payload, ?int $actorId, ?int $allowedBranchId = null): CrmLead
    {
        return TransactionRetrier::run(function () use ($lead, $payload, $actorId, $allowedBranchId): CrmLead {
            /** @var CrmLead $locked */
            $locked = CrmLead::query()->whereKey($lead->id)->lockForUpdate()->firstOrFail();

            $this->guardConvertible($locked);

            $customer = $this->resolveCustomer($locked, $payload['existing_customer_id'] ?? null, $allowedBranchId);

            $opportunity = ($payload['create_opportunity'] ?? true) === false
                ? null
                : $this->createOpportunity($locked, $customer, $payload, $actorId);

            $locked->forceFill([
                'status' => CrmLead::STATUS_CONVERTED,
                'converted_customer_id' => $customer->id,
                'converted_opportunity_id' => $opportunity?->id,
                'converted_at' => Carbon::now(),
            ])->save();

            return $locked->refresh();
        }, 'concurrency.conflict');
    }

    private function guardConvertible(CrmLead $lead): void
    {
        if (
            $lead->status === CrmLead::STATUS_CONVERTED
            || $lead->converted_at !== null
            || $lead->converted_customer_id !== null
            || $lead->converted_opportunity_id !== null
        ) {
            throw ApiErrorException::translated(422, 'crm.lead_already_converted', 'crm.lead_already_converted');
        }

        if ($lead->status === CrmLead::STATUS_DISQUALIFIED) {
            throw ApiErrorException::translated(422, 'crm.lead_unqualified', 'crm.lead_unqualified');
        }
    }

    /**
     * @param  int|null  $allowedBranchId  Cabang scope pemanggil (null = unscoped).
     */
    private function resolveCustomer(CrmLead $lead, mixed $existingCustomerId, ?int $allowedBranchId): Customer
    {
        if ($existingCustomerId !== null) {
            /** @var Customer|null $existing */
            $existing = Customer::query()->whereKey((int) $existingCustomerId)->first();

            // Pemanggil branch-scoped: tidak tidak-ada dan lintas-cabang dibalas sama (tanpa oracle keberadaan).
            if ($allowedBranchId !== null) {
                if ($existing === null || $existing->branch_id !== $lead->branch_id) {
                    throw ApiErrorException::translated(422, 'crm.customer_not_found', 'crm.customer_not_found');
                }

                return $existing;
            }

            if ($existing === null) {
                throw ApiErrorException::translated(422, 'crm.customer_not_found', 'crm.customer_not_found');
            }

            if ($existing->branch_id !== $lead->branch_id) {
                throw ApiErrorException::translated(422, 'crm.customer_branch_mismatch', 'crm.customer_branch_mismatch');
            }

            return $existing;
        }

        if (blank($lead->email)) {
            throw ApiErrorException::translated(422, 'crm.lead_email_required', 'crm.lead_email_required');
        }

        $customer = new Customer(['branch_id' => $lead->branch_id]);
        $companyId = Customer::resolveCompanyIdFor($customer);
        $sameEmail = Customer::query()->where('email', $lead->email);
        CompanyQueryScope::apply($sameEmail, $companyId);

        if ($sameEmail->exists()) {
            throw ApiErrorException::translated(422, 'crm.customer_email_taken', 'crm.customer_email_taken');
        }

        $categoryId = CustomerCategory::query()->orderBy('id')->value('id');

        if ($categoryId === null) {
            throw ApiErrorException::translated(422, 'crm.customer_category_missing', 'crm.customer_category_missing');
        }

        $customer->fill([
            'company_id' => $companyId,
            'name' => $lead->company_name,
            'email' => $lead->email,
            'phone' => $lead->phone !== null ? mb_substr($lead->phone, 0, 20) : null,
            'address' => $lead->address ?? '-',
            'category_id' => $categoryId,
            'status' => 'active',
            'notes' => $lead->notes,
        ])->save();

        return $customer;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createOpportunity(CrmLead $lead, Customer $customer, array $payload, ?int $actorId): CrmOpportunity
    {
        $now = Carbon::now();

        $opportunity = CrmOpportunity::query()->create([
            'opportunity_number' => $this->numbers->execute(
                documentType: 'crm_opportunity',
                prefix: self::OPPORTUNITY_PREFIX,
                branchId: $lead->branch_id,
                date: $now,
                companyId: $lead->company_id,
                existingModel: CrmOpportunity::class,
                numberColumn: 'opportunity_number',
            ),
            'branch_id' => $lead->branch_id,
            'company_id' => $lead->company_id,
            'crm_lead_id' => $lead->id,
            'customer_id' => $customer->id,
            'owner_id' => $lead->owner_id,
            'title' => $payload['opportunity_title'] ?? $lead->company_name,
            'stage' => CrmOpportunity::STAGE_QUALIFICATION,
            'probability' => self::OPPORTUNITY_PROBABILITY,
            'expected_amount' => $payload['expected_amount'] ?? $lead->estimated_value,
            'currency' => $lead->currency,
            'status' => CrmOpportunity::STATUS_OPEN,
            'created_by' => $actorId,
        ]);

        // Aman bila pipeline CRM belum di-seed (AssignPipelineAction mengembalikan null).
        $this->assignPipeline->execute($opportunity);

        return $opportunity;
    }
}
