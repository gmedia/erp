<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Branch;
use App\Models\Employee;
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
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $employees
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

    protected function abortUnlessEmployeeInTenantScope(Request $request, mixed $employeeId, bool $withBranch = true): void
    {
        if (! is_scalar($employeeId)) {
            return;
        }

        $id = filter_var($employeeId, FILTER_VALIDATE_INT);

        if ($id === false || $id < 1) {
            return;
        }

        $user = $request->user();
        $companyId = app(CompanyScopeResolver::class)->resolve($request, $user);

        $employment = Employment::query()
            ->with('branch:id,company_id')
            ->where('employee_id', $id)
            ->where('is_current', true)
            ->orderBy('id')
            ->first(['id', 'employee_id', 'company_id', 'branch_id']);

        $defaultCompanyId = app(CompanyScopeResolver::class)->defaultCompanyId();

        // ID karyawan tak ada = 404 seragam dengan karyawan lintas perusahaan (tanpa oracle keberadaan).
        if ($employment === null && ! Employee::query()->whereKey($id)->exists()) {
            throw new NotFoundHttpException;
        }

        // Karyawan tanpa penempatan aktif (legacy) = perusahaan default tanpa cabang: user ber-scope cabang ditolak.
        // Penempatan legacy tanpa company_id mengikuti cabangnya, lalu perusahaan default.
        $employmentCompanyId = $employment === null
            ? $defaultCompanyId
            : ($employment->getAttribute('company_id') ?? data_get($employment, 'branch.company_id') ?? $defaultCompanyId);
        $employmentCompanyId = $employmentCompanyId !== null ? (int) $employmentCompanyId : null;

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

    /**
     * Cabang pada payload (mis. `records.*.branch_id`) milik perusahaan lain -> 404 seragam (anti-oracle).
     * Cabang tak ada / nilai non-integer dilewati agar rules validasi yang menjawab. Cabang legacy tanpa
     * `company_id` dianggap milik perusahaan default.
     */
    protected function abortUnlessPayloadBranchInTenantCompany(Request $request, mixed $branchId): void
    {
        if (! is_scalar($branchId)) {
            return;
        }

        $id = filter_var($branchId, FILTER_VALIDATE_INT);

        if ($id === false || $id < 1) {
            return;
        }

        $resolver = app(CompanyScopeResolver::class);
        $companyId = $resolver->resolve($request, $request->user());

        if ($companyId === null) {
            return;
        }

        $branch = Branch::query()->whereKey($id)->first(['id', 'company_id']);

        if ($branch === null) {
            // Cabang tak ada = 404 seragam dengan cabang lintas perusahaan (tanpa oracle keberadaan).
            throw new NotFoundHttpException;
        }

        $branchCompanyId = $branch->company_id !== null ? (int) $branch->company_id : $resolver->defaultCompanyId();

        if ($branchCompanyId !== null && $branchCompanyId !== $companyId) {
            throw new NotFoundHttpException;
        }
    }
}
