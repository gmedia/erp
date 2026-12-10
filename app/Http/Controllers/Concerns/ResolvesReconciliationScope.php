<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Banking\ReconciliationCompanyResolver;
use App\Models\BankReconciliation;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Visibilitas record rekonsiliasi bank (T5B-PR9, #1301).
 *
 * `bank_reconciliations` legacy tidak punya `company_id`; perusahaan diturunkan lewat
 * `ReconciliationCompanyResolver`. Record perusahaan lain dijawab 404 agar keberadaan
 * data lintas tenant tidak bocor.
 */
trait ResolvesReconciliationScope
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    protected function assertReconciliationVisible(Request $request, BankReconciliation $bankReconciliation): void
    {
        $this->abortUnlessBranchInScope($bankReconciliation->branch_id);

        $companyId = $this->activeCompanyId($request);
        $recordCompanyId = app(ReconciliationCompanyResolver::class)->resolve($bankReconciliation);

        if ($recordCompanyId !== null && $recordCompanyId !== $companyId) {
            throw new NotFoundHttpException;
        }
    }
}
