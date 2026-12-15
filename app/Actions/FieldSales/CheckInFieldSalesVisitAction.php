<?php

namespace App\Actions\FieldSales;

use App\Actions\FieldSales\Concerns\ValidatesFieldSalesCoordinates;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\CrmActivity;
use App\Models\CrmLead;
use App\Models\Customer;
use App\Models\FieldSalesVisit;
use App\Models\User;
use App\Support\Access\BranchScopeResolver;
use App\Support\Company\CompanyQueryScope;
use App\Support\FieldSales\FieldSalesUserScopeResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Check-in kunjungan Field Sales (T6C-FS-PR2, #1457).
 *
 * Aturan:
 * - koordinat check-in wajib dalam rentang lat -90..90 / lng -180..180, akurasi >= 0;
 * - persetujuan (consent) wajib; `consent_given_at` diisi waktu check-in dan
 *   `retention_until` dihitung dari `config('field_sales.retention_months')` (default 24 bulan);
 * - target `sales_user_id` wajib berada di perusahaan & cabang kunjungan (atau aktor sendiri);
 *   hanya user dengan `view_all_branches` yang boleh menargetkan sales lain;
 * - hanya boleh ada satu kunjungan aktif (`checked_in`) per `sales_user_id` pada perusahaan + cabang;
 * - pelanggan/prospek yang ditautkan wajib berada di cabang & perusahaan yang sama;
 * - jejak aktivitas dicatat sebagai `CrmActivity` dengan subjek kunjungan.
 */
class CheckInFieldSalesVisitAction
{
    use ValidatesFieldSalesCoordinates;

    public function __construct(
        private readonly RecordFieldSalesVisitActivityAction $activities,
        private readonly FieldSalesUserScopeResolver $userScopes,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Branch $branch, array $data, ?User $actor = null): FieldSalesVisit
    {
        $salesUserId = isset($data['sales_user_id'])
            ? (int) $data['sales_user_id']
            : $actor?->id;

        if ($salesUserId === null || $salesUserId <= 0) {
            throw ApiErrorException::translated(422, 'field_sales.sales_user_required', 'field_sales.sales_user_required');
        }

        $salesUser = User::query()->find($salesUserId);

        if (! $salesUser instanceof User) {
            throw ApiErrorException::translated(422, 'field_sales.sales_user_required', 'field_sales.sales_user_required');
        }

        $companyId = $branch->company_id !== null
            ? (int) $branch->company_id
            : app(CompanyScopeResolver::class)->defaultCompanyId();

        $this->assertSalesUserInScope($salesUser, $actor, $branch, $companyId);

        if (! filter_var($data['consent_given'] ?? $data['consent'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw ApiErrorException::translated(422, 'field_sales.consent_required', 'field_sales.consent_required');
        }

        $lat = $data['check_in_lat'] ?? null;
        $lng = $data['check_in_lng'] ?? null;
        $accuracy = $data['check_in_accuracy_m'] ?? null;

        $this->assertCoordinatesPair($lat, $lng);
        $this->assertAccuracy($accuracy);

        $customerId = $this->resolveCustomerId($data, $branch, $companyId);
        $crmLeadId = $this->resolveCrmLeadId($data, $branch, $companyId);

        $checkInAt = isset($data['check_in_at'])
            ? Carbon::parse((string) $data['check_in_at'])
            : Carbon::now();

        $retentionMonths = (int) config('field_sales.retention_months', 24);

        if ($retentionMonths <= 0) {
            $retentionMonths = 24;
        }

        $retentionUntil = $checkInAt->copy()->addMonths($retentionMonths)->toDateString();
        $actorId = $actor?->id;

        return DB::transaction(function () use (
            $branch,
            $companyId,
            $salesUserId,
            $customerId,
            $crmLeadId,
            $checkInAt,
            $lat,
            $lng,
            $accuracy,
            $retentionUntil,
            $actorId,
            $data,
        ): FieldSalesVisit {
            // Serialisasi check-in per sales user agar dua request paralel tidak membuat dua visit aktif.
            User::query()->whereKey($salesUserId)->lockForUpdate()->first();

            $activeQuery = FieldSalesVisit::query()
                ->where('sales_user_id', $salesUserId)
                ->where('branch_id', $branch->id)
                ->where('status', FieldSalesVisit::STATUS_CHECKED_IN);

            CompanyQueryScope::apply($activeQuery, $companyId);

            if ($activeQuery->exists()) {
                throw ApiErrorException::translated(422, 'field_sales.visit_already_active', 'field_sales.visit_already_active');
            }

            $visit = FieldSalesVisit::query()->create([
                'company_id' => $companyId,
                'branch_id' => $branch->id,
                'sales_user_id' => $salesUserId,
                'customer_id' => $customerId,
                'crm_lead_id' => $crmLeadId,
                'check_in_at' => $checkInAt,
                'check_in_lat' => $lat,
                'check_in_lng' => $lng,
                'check_in_accuracy_m' => $accuracy,
                'check_out_at' => null,
                'check_out_lat' => null,
                'check_out_lng' => null,
                'status' => FieldSalesVisit::STATUS_CHECKED_IN,
                'purpose' => isset($data['purpose']) ? (string) $data['purpose'] : null,
                'notes' => isset($data['notes']) ? (string) $data['notes'] : null,
                'consent_given_at' => $checkInAt,
                'retention_until' => $retentionUntil,
            ]);

            $this->activities->execute(
                $visit,
                'Field sales visit check-in',
                $visit->purpose !== null ? 'Purpose: ' . $visit->purpose : null,
                CrmActivity::STATUS_COMPLETED,
                $actorId ?? $salesUserId,
                $checkInAt,
            );

            return $visit->load(FieldSalesVisit::RESOURCE_RELATIONS);
        });
    }

    private function assertSalesUserInScope(
        User $salesUser,
        ?User $actor,
        Branch $branch,
        ?int $companyId,
    ): void {
        $isSelf = $actor !== null && (int) $actor->id === (int) $salesUser->id;
        $actorCanAssignOthers = $actor !== null
            && app(BranchScopeResolver::class)->userCanViewAllBranches($actor);

        if (! $isSelf && $actor !== null && ! $actorCanAssignOthers) {
            throw ApiErrorException::translated(422, 'field_sales.sales_user_required', 'field_sales.sales_user_required');
        }

        $scope = $this->userScopes->resolve($salesUser);
        $targetCompanyId = $scope['company_id'];
        $targetBranchId = $scope['branch_id'];

        if ($companyId !== null && $targetCompanyId !== null && $targetCompanyId !== $companyId) {
            throw ApiErrorException::translated(422, 'field_sales.sales_user_required', 'field_sales.sales_user_required');
        }

        if ($targetBranchId !== null && $targetBranchId !== (int) $branch->id) {
            throw ApiErrorException::translated(422, 'field_sales.sales_user_required', 'field_sales.sales_user_required');
        }

        if (! $isSelf && ($targetCompanyId === null || $targetBranchId === null)) {
            throw ApiErrorException::translated(422, 'field_sales.sales_user_required', 'field_sales.sales_user_required');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveCustomerId(array $data, Branch $branch, ?int $companyId): ?int
    {
        if (! isset($data['customer_id'])) {
            return null;
        }

        $customer = Customer::query()->find((int) $data['customer_id']);

        if ($customer === null) {
            throw ApiErrorException::translated(422, 'field_sales.customer_not_found', 'field_sales.customer_not_found');
        }

        $customerCompanyId = app(CompanyScopeResolver::class)->normalizeCompanyId(
            $customer->company_id !== null ? (int) $customer->company_id : null,
        );

        if (
            (int) $customer->branch_id !== (int) $branch->id
            || ($companyId !== null && $customerCompanyId !== null && $customerCompanyId !== $companyId)
        ) {
            throw ApiErrorException::translated(422, 'field_sales.customer_branch_mismatch', 'field_sales.customer_branch_mismatch');
        }

        return (int) $customer->id;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveCrmLeadId(array $data, Branch $branch, ?int $companyId): ?int
    {
        if (! isset($data['crm_lead_id'])) {
            return null;
        }

        $lead = CrmLead::query()->find((int) $data['crm_lead_id']);

        if ($lead === null) {
            throw ApiErrorException::translated(422, 'field_sales.lead_not_found', 'field_sales.lead_not_found');
        }

        $leadCompanyId = app(CompanyScopeResolver::class)->normalizeCompanyId(
            $lead->company_id !== null ? (int) $lead->company_id : null,
        );

        if (
            (int) $lead->branch_id !== (int) $branch->id
            || ($companyId !== null && $leadCompanyId !== null && $leadCompanyId !== $companyId)
        ) {
            throw ApiErrorException::translated(422, 'field_sales.lead_branch_mismatch', 'field_sales.lead_branch_mismatch');
        }

        return (int) $lead->id;
    }
}
