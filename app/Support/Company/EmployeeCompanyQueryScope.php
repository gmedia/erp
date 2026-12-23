<?php

namespace App\Support\Company;

use App\Domain\Company\CompanyScopeResolver;
use Illuminate\Database\Eloquent\Builder;

/**
 * Batas perusahaan untuk query karyawan. Tabel `employees` tidak punya `company_id`: perusahaan mengikuti
 * penempatan aktif, lalu cabang penempatan itu, lalu perusahaan default (selaras CompanyQueryScope).
 */
final class EmployeeCompanyQueryScope
{
    /**
     * `$companyId` dan `$branchId` null = tanpa batasan.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $employees
     */
    public static function apply(Builder $employees, ?int $companyId, ?int $branchId = null): void
    {
        if ($companyId === null && $branchId === null) {
            return;
        }

        $employees->where(function (Builder $scope) use ($companyId, $branchId): void {
            $scope->whereHas('currentEmployment', function (Builder $employment) use ($companyId, $branchId): void {
                if ($companyId !== null) {
                    $defaultCompanyId = app(CompanyScopeResolver::class)->defaultCompanyId();

                    // Baris employment legacy tanpa company_id: turunkan dari cabangnya, lalu perusahaan default.
                    $employment->where(function (Builder $companyScope) use ($companyId, $defaultCompanyId): void {
                        $companyScope->where('employments.company_id', $companyId)
                            ->orWhere(function (Builder $legacy) use ($companyId, $defaultCompanyId): void {
                                $legacy->whereNull('employments.company_id')
                                    ->where(function (Builder $viaBranch) use ($companyId, $defaultCompanyId): void {
                                        $viaBranch->whereHas('branch', fn (Builder $branch) => $branch->where('branches.company_id', $companyId));

                                        if ($companyId === $defaultCompanyId) {
                                            $viaBranch->orWhereDoesntHave('branch', fn (Builder $branch) => $branch->whereNotNull('branches.company_id'));
                                        }
                                    });
                            });
                    });
                }

                if ($branchId !== null) {
                    $employment->where('employments.branch_id', $branchId);
                }
            });

            // Karyawan tanpa penempatan aktif (data legacy) dianggap milik perusahaan default dan tanpa cabang,
            // sehingga hanya terlihat oleh user tanpa batas cabang di perusahaan default.
            if ($branchId === null && $companyId === app(CompanyScopeResolver::class)->defaultCompanyId()) {
                $scope->orWhereDoesntHave('currentEmployment');
            }
        });
    }
}
