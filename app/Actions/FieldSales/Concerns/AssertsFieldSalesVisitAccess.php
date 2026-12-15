<?php

namespace App\Actions\FieldSales\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\FieldSalesVisit;
use App\Models\User;
use App\Support\Access\BranchScopeResolver;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Pemeriksaan akses aksi Field Sales Visit (T6C-FS-PR2, #1457):
 * - cabang/perusahaan kunjungan harus dalam cakupan user (404, anti-IDOR);
 * - hanya pemilik kunjungan (`sales_user_id`) atau user dengan `view_all_branches`
 *   yang boleh mengubah/menutup/membatalkan/menambah foto kunjungan (403).
 */
trait AssertsFieldSalesVisitAccess
{
    protected function assertCanModify(FieldSalesVisit $visit, ?User $actor): void
    {
        if ($actor === null) {
            return;
        }

        $employee = $actor->employee;

        if ($employee !== null) {
            $allowedBranchId = app(BranchScopeResolver::class)->resolve($actor, null);

            if ($allowedBranchId !== null && (int) $visit->branch_id !== $allowedBranchId) {
                throw new NotFoundHttpException;
            }

            $companies = app(CompanyScopeResolver::class);
            $employmentCompanyId = $companies->normalizeCompanyId($companies->userCompanyId($actor));
            $visitCompanyId = $companies->normalizeCompanyId(
                $visit->company_id !== null ? (int) $visit->company_id : null,
            );

            if (
                $employmentCompanyId !== null
                && $visitCompanyId !== null
                && $employmentCompanyId !== $visitCompanyId
                && ! $employee->hasPermission('view_all_companies')
            ) {
                throw new NotFoundHttpException;
            }
        }

        if (
            (int) $visit->sales_user_id !== (int) $actor->id
            && ! ($employee?->hasPermission('view_all_branches') ?? false)
        ) {
            throw ApiErrorException::translated(403, 'field_sales.visit_not_owner', 'field_sales.visit_not_owner');
        }
    }
}
