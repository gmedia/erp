<?php

namespace App\Actions\Crm;

use App\Actions\SalesQuotations\StoreSalesQuotationAction;
use App\Exceptions\ApiErrorException;
use App\Models\CrmOpportunity;
use App\Models\Customer;
use App\Models\SalesQuotation;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * 1-click konversi peluang CRM menjadi draft penawaran penjualan (T2C-PR3, #1009).
 *
 * Satu transaksi di bawah kunci baris peluang. Tahap `qualification` & `needs_analysis` dimajukan
 * otomatis ke `proposal` lewat TransitionCrmOpportunityStageAction (riwayat pipeline ikut tercatat).
 * Tahap `proposal` & `negotiation` dipertahankan.
 */
class ConvertOpportunityToQuotationAction
{
    private const DEFAULT_VALID_DAYS = 14;

    public function __construct(
        private readonly StoreSalesQuotationAction $storeQuotation,
        private readonly TransitionCrmOpportunityStageAction $transitionStage,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  Sudah tervalidasi (ConvertOpportunityToQuotationRequest).
     * @param  int|null  $allowedBranchId  Cabang scope pemanggil (null = unscoped).
     * @return array{opportunity: CrmOpportunity, sales_quotation: SalesQuotation}
     */
    public function execute(CrmOpportunity $opportunity, array $payload, ?int $actorId, ?int $allowedBranchId = null): array
    {
        return TransactionRetrier::run(function () use ($opportunity, $payload, $actorId, $allowedBranchId): array {
            /** @var CrmOpportunity $locked */
            $locked = CrmOpportunity::query()->whereKey($opportunity->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CrmOpportunity::STATUS_OPEN) {
                throw ApiErrorException::translated(422, 'crm.opportunity_closed', 'crm.opportunity_closed');
            }

            if ($locked->sales_quotation_id !== null || $locked->salesQuotations()->exists()) {
                throw ApiErrorException::translated(422, 'crm.opportunity_already_quoted', 'crm.opportunity_already_quoted');
            }

            $customerId = $this->resolveCustomerId($locked, $payload['customer_id'] ?? null, $allowedBranchId);

            $quotation = $this->storeQuotation->execute(
                $this->quotationAttributes($locked, $customerId, $payload),
                $payload['items'],
                $actorId,
            );

            // Simpan tautan & pelanggan sebelum transisi: TransitionCrmOpportunityStageAction memuat ulang baris.
            $locked->forceFill([
                'customer_id' => $customerId,
                'sales_quotation_id' => $quotation->id,
            ])->save();

            $this->advanceToProposal($locked);

            return [
                'opportunity' => $locked->refresh()->load(CrmOpportunity::RESOURCE_RELATIONS)->loadCount('activities'),
                'sales_quotation' => $quotation->refresh(),
            ];
        }, 'concurrency.conflict');
    }

    /**
     * Pelanggan wajib tersedia. Pemanggil branch-scoped: ID tidak ada dan lintas-cabang dibalas sama (422).
     */
    private function resolveCustomerId(CrmOpportunity $opportunity, mixed $payloadCustomerId, ?int $allowedBranchId): int
    {
        $customerId = $opportunity->customer_id ?? ($payloadCustomerId !== null ? (int) $payloadCustomerId : null);

        if ($customerId === null) {
            throw ApiErrorException::translated(422, 'crm.opportunity_customer_required', 'crm.opportunity_customer_required');
        }

        if ($opportunity->customer_id !== null) {
            return $customerId;
        }

        /** @var Customer|null $customer */
        $customer = Customer::query()->whereKey($customerId)->first();

        // Branch-scoped: tidak ada dan lintas-cabang sama-sama `not_found` (tanpa oracle).
        $code = $allowedBranchId !== null ? 'crm.customer_not_found' : 'crm.customer_branch_mismatch';

        if ($customer === null) {
            throw ApiErrorException::translated(422, 'crm.customer_not_found', 'crm.customer_not_found');
        }

        if ($customer->branch_id !== $opportunity->branch_id) {
            throw ApiErrorException::translated(422, $code, $code);
        }

        return $customerId;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function quotationAttributes(CrmOpportunity $opportunity, int $customerId, array $payload): array
    {
        $quotationDate = isset($payload['quotation_date']) ? Carbon::parse((string) $payload['quotation_date']) : Carbon::today();

        // company_id di luar array_filter: null tidak boleh jatuh ke DEFAULT 1 (FK 1452).
        $optional = array_filter([
            'department_id' => $payload['department_id'] ?? null,
            'payment_terms' => $payload['payment_terms'] ?? null,
            'notes' => $payload['notes'] ?? $opportunity->notes,
        ], fn ($value) => $value !== null);

        return [
            ...$optional,
            'branch_id' => $opportunity->branch_id,
            'company_id' => $opportunity->company_id ?? $opportunity->branch->company_id,
            'customer_id' => $customerId,
            'crm_opportunity_id' => $opportunity->id,
            'quotation_date' => $quotationDate->toDateString(),
            'valid_until' => $payload['valid_until'] ?? $quotationDate->copy()->addDays(self::DEFAULT_VALID_DAYS)->toDateString(),
        ];
    }

    /**
     * Memajukan tahap sebelum `proposal` secara berurutan. Tahap lain (proposal/negotiation) dibiarkan.
     */
    private function advanceToProposal(CrmOpportunity $opportunity): void
    {
        // Izin rute crm_opportunity.convert + sales_quotation.create sudah memberi otorisasi;
        // izin edit pipeline tidak diminta lagi untuk langkah otomatis ini.
        if ($opportunity->stage === CrmOpportunity::STAGE_QUALIFICATION) {
            $opportunity = $this->transitionStage->execute(
                $opportunity,
                CrmOpportunity::STAGE_NEEDS_ANALYSIS,
                enforcePipelinePermission: false,
            );
        }

        if ($opportunity->stage === CrmOpportunity::STAGE_NEEDS_ANALYSIS) {
            $this->transitionStage->execute(
                $opportunity,
                CrmOpportunity::STAGE_PROPOSAL,
                enforcePipelinePermission: false,
            );
        }
    }
}
