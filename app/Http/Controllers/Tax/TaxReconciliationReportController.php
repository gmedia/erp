<?php

namespace App\Http\Controllers\Tax;

use App\Actions\Reports\TaxReconciliationReportAction;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tax\IndexTaxReconciliationReportRequest;
use Illuminate\Http\JsonResponse;

/**
 * Laporan Rekonsiliasi SPT Masa. Cabang dipaksa ke scope caller (`ResolvesBranchScope`).
 */
class TaxReconciliationReportController extends Controller
{
    use ResolvesBranchScope;

    public function index(IndexTaxReconciliationReportRequest $request, TaxReconciliationReportAction $action): JsonResponse
    {
        $branchId = $this->resolveBranchScope($request->integer('branch_id') ?: null);

        return response()->json([
            'data' => $action->execute(
                $branchId,
                (int) $request->integer('tax_period_year'),
                (int) $request->integer('tax_period_month'),
            ),
        ]);
    }
}
