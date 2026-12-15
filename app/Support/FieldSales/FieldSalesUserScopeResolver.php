<?php

namespace App\Support\FieldSales;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Branch;
use App\Models\FieldSalesVisit;
use App\Models\User;

/**
 * Resolusi cakupan perusahaan/cabang sales user untuk Field Sales Visit.
 *
 * Employment legacy tanpa `company_id` diturunkan dari cabangnya lalu dinormalisasi ke
 * perusahaan default (selaras CompanyQueryScope). User tanpa employment dianggap tidak
 * memiliki cakupan cabang/perusahaan yang dapat diverifikasi.
 */
final class FieldSalesUserScopeResolver
{
    public function __construct(
        private readonly CompanyScopeResolver $companies,
    ) {}

    /**
     * @return array{company_id: int|null, branch_id: int|null}
     */
    public function resolve(User $user): array
    {
        $employment = $user->employee?->currentEmployment;

        if ($employment === null) {
            return ['company_id' => null, 'branch_id' => null];
        }

        $branchRaw = $employment->getAttribute('branch_id');
        $companyRaw = $employment->getAttribute('company_id');
        $branchId = $branchRaw !== null ? (int) $branchRaw : null;
        $companyId = $companyRaw !== null ? (int) $companyRaw : null;

        if ($companyId === null && $branchId !== null) {
            $branchCompanyId = $employment->relationLoaded('branch')
                ? $employment->branch?->company_id
                : Branch::query()->whereKey($branchId)->value('company_id');

            $companyId = $branchCompanyId !== null ? (int) $branchCompanyId : null;
        }

        return [
            'company_id' => $this->companies->normalizeCompanyId($companyId),
            'branch_id' => $branchId,
        ];
    }

    public function userBelongsToVisit(User $user, FieldSalesVisit $visit): bool
    {
        $scope = $this->resolve($user);

        if ($scope['company_id'] === null || $scope['branch_id'] === null) {
            return false;
        }

        $visitCompanyId = $this->companies->normalizeCompanyId(
            $visit->company_id !== null ? (int) $visit->company_id : null,
        );

        if ($visitCompanyId === null) {
            return false;
        }

        return $scope['company_id'] === $visitCompanyId
            && $scope['branch_id'] === (int) $visit->branch_id;
    }
}
