<?php

namespace App\Http\Controllers\Tax;

use App\Actions\Reports\TaxReconciliationReportAction;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tax\IndexTaxReconciliationReportRequest;
use App\Models\Branch;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Laporan Rekonsiliasi SPT Masa. Cabang dipaksa ke scope caller (`ResolvesBranchScope`).
 */
class TaxReconciliationReportController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(IndexTaxReconciliationReportRequest $request, TaxReconciliationReportAction $action): JsonResponse
    {
        $requestedBranchId = $request->integer('branch_id') ?: null;

        // Cabang asing dan ID tak ada sama-sama 404 agar tidak ada oracle keberadaan cabang.
        if ($requestedBranchId !== null) {
            $this->ensureRecordInAllowedBranch($requestedBranchId, $this->resolveBranchScope(null));

            if (! Branch::query()->whereKey($requestedBranchId)->exists()) {
                throw new NotFoundHttpException;
            }
        }

        $branchId = $this->resolveBranchScope($requestedBranchId);

        return response()->json([
            'data' => $action->execute(
                $branchId,
                (int) $request->integer('tax_period_year'),
                (int) $request->integer('tax_period_month'),
                $this->activeCompanyId($request),
            ),
        ]);
    }
}
