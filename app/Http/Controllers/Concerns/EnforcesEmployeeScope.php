<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Employment;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Isolasi perusahaan & cabang untuk record HR yang hanya menunjuk `employee_id` (#1178).
 *
 * Karyawan target wajib berpenempatan aktif di perusahaan aktif request; bila `$withBranch`,
 * cabangnya juga wajib dalam cakupan user (single-branch tidak boleh menyentuh cabang lain, dan
 * `view_all_branches` tidak pernah melintasi perusahaan tanpa `view_all_companies`).
 *
 * Penolakan selalu 404 (karyawan asing dan ID tak ada sama-sama 404, tanpa oracle lintas tenant).
 * Nilai non-skalar/non-integer dilewati agar rules validasi yang menjawab 422 (bukan 500).
 * Trait mandiri: aman dipakai di controller maupun FormRequest.
 */
trait EnforcesEmployeeScope
{
    /**
     * Batasi query karyawan (atau relasi `employee`) ke perusahaan aktif dan cabang yang diizinkan user.
     *
     * @param  Builder<Model>  $employees
     */
    protected function applyEmployeeTenantScope(Builder $employees, Request $request): void
    {
        $user = $request->user();
        $companyId = app(CompanyScopeResolver::class)->resolve($request, $user);
        $branchId = app(BranchScopeResolver::class)->resolve($user, null, companyId: $companyId);

        // Tanpa batas perusahaan/cabang (instalasi tanpa tabel perusahaan, user tanpa cabang) tidak ada filter.
        if ($companyId === null && $branchId === null) {
            return;
        }

        $employees->where(function (Builder $scope) use ($companyId, $branchId): void {
            $scope->whereHas('currentEmployment', function (Builder $employment) use ($companyId, $branchId): void {
                if ($companyId !== null) {
                    $employment->where('employments.company_id', $companyId);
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

    protected function abortUnlessEmployeeInTenantScope(Request $request, mixed $employeeId, bool $withBranch = true): void
    {
        if (! is_scalar($employeeId) || is_bool($employeeId)) {
            return;
        }

        $id = filter_var($employeeId, FILTER_VALIDATE_INT);

        if ($id === false || $id < 1) {
            return;
        }

        $user = $request->user();
        $companyId = app(CompanyScopeResolver::class)->resolve($request, $user);

        $employment = Employment::query()
            ->where('employee_id', $id)
            ->where('is_current', true)
            ->orderBy('id')
            ->first(['id', 'employee_id', 'company_id', 'branch_id']);

        // Karyawan tanpa penempatan aktif (legacy) = perusahaan default tanpa cabang: user ber-scope cabang ditolak.
        $employmentCompanyId = $employment === null
            ? app(CompanyScopeResolver::class)->defaultCompanyId()
            : (int) $employment->company_id;

        if ($companyId !== null && $employmentCompanyId !== null && $employmentCompanyId !== $companyId) {
            throw new NotFoundHttpException;
        }

        if (! $withBranch) {
            return;
        }

        $allowedBranchId = app(BranchScopeResolver::class)->resolve($user, null, companyId: $companyId);

        if ($allowedBranchId !== null && ($employment?->branch_id === null ? null : (int) $employment->branch_id) !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }
}
