<?php

namespace App\Http\Controllers;

use App\Actions\Budgets\AcknowledgeBudgetThresholdAlertAction;
use App\Actions\Budgets\IndexBudgetThresholdAlertsAction;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Budgets\IndexBudgetAlertRequest;
use App\Http\Resources\Budgets\BudgetThresholdAlertResource;
use App\Models\BudgetThresholdAlert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Peringatan ambang anggaran 80/90/100% (#2357). Query dan aksi dibatasi perusahaan aktif
 * serta cabang pengguna (record tanpa cabang = tingkat perusahaan).
 */
class BudgetThresholdAlertController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(IndexBudgetAlertRequest $request, IndexBudgetThresholdAlertsAction $action): JsonResponse
    {
        $paginator = $action->execute(
            $request->validated(),
            $this->activeCompanyId($request),
            $this->resolveBranchFromRequest($request),
        );

        return BudgetThresholdAlertResource::collection($paginator)->response();
    }

    public function show(BudgetThresholdAlert $alert): JsonResponse
    {
        $this->ensureAlertInBranchScope($alert);

        $alert->load(['budget', 'budgetLine.account', 'acknowledger']);

        return (new BudgetThresholdAlertResource($alert))->response();
    }

    public function acknowledge(
        BudgetThresholdAlert $alert,
        AcknowledgeBudgetThresholdAlertAction $action,
        Request $request,
    ): JsonResponse {
        $this->ensureAlertInBranchScope($alert);

        $updated = $action->execute($alert, (int) $request->user()->id);

        return (new BudgetThresholdAlertResource($updated))->response();
    }

    private function ensureAlertInBranchScope(BudgetThresholdAlert $alert): void
    {
        $this->abortUnlessBranchInActiveCompany(request(), $alert->branch_id);

        $scopedBranchId = $this->resolveBranchScope(null);

        if (
            $scopedBranchId !== null
            && $alert->branch_id !== null
            && (int) $alert->branch_id !== $scopedBranchId
        ) {
            abort(404);
        }
    }
}
