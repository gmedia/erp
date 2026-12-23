<?php

namespace App\Domain\Banking;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\BankReconciliation;
use App\Models\Branch;
use App\Models\Employment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Perusahaan pemilik record rekonsiliasi bank (T5B-PR9, #1301).
 *
 * `bank_reconciliations` legacy belum punya kolom `company_id`; perusahaan diturunkan
 * dari cabang, lalu pembuat (employment), lalu perusahaan default. Dipakai bersama oleh
 * impor statement dan auto-match agar konteks perusahaan tidak berbeda antar endpoint.
 */
class ReconciliationCompanyResolver
{
    public function __construct(private readonly CompanyScopeResolver $companies) {}

    public function resolve(BankReconciliation $bankReconciliation): ?int
    {
        if ($bankReconciliation->branch_id !== null) {
            $companyId = Branch::query()->whereKey($bankReconciliation->branch_id)->value('company_id');

            if ($companyId !== null) {
                return (int) $companyId;
            }
        }

        if ($bankReconciliation->created_by !== null) {
            $creator = User::query()
                ->with('employee.currentEmployment.branch')
                ->find($bankReconciliation->created_by);

            $employment = $creator?->employee?->currentEmployment;
            $companyId = $employment !== null
                ? ($employment->company_id ?? $employment->branch?->company_id)
                : null;

            if ($companyId !== null) {
                return (int) $companyId;
            }
        }

        return $this->companies->defaultCompanyId();
    }

    /**
     * Versi query dari {@see resolve()} untuk daftar dan ekspor. `$companyId` null = tanpa batasan.
     *
     * @param  Builder<BankReconciliation>  $query
     */
    public function limitQuery(Builder $query, ?int $companyId): void
    {
        if ($companyId === null) {
            return;
        }

        $branchCompany = Branch::query()
            ->select('branches.company_id')
            ->whereColumn('branches.id', 'bank_reconciliations.branch_id');
        $creatorCompany = Employment::query()
            ->selectRaw('COALESCE(employments.company_id, branches.company_id)')
            ->join('employees', 'employees.id', '=', 'employments.employee_id')
            ->leftJoin('branches', 'branches.id', '=', 'employments.branch_id')
            ->whereColumn('employees.user_id', 'bank_reconciliations.created_by')
            ->where('employments.is_current', true)
            ->orderBy('employments.id')
            ->limit(1);

        $query->whereRaw(
            "COALESCE(({$branchCompany->toSql()}), ({$creatorCompany->toSql()}), ?) = ?",
            [
                ...$branchCompany->getBindings(),
                ...$creatorCompany->getBindings(),
                $this->companies->defaultCompanyId(),
                $companyId,
            ],
        );
    }
}
