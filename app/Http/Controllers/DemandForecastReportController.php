<?php

namespace App\Http\Controllers;

use App\Actions\Reports\ExportDemandForecastReportAction;
use App\Actions\Reports\IndexDemandForecastReportAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Reports\ExportDemandForecastReportRequest;
use App\Http\Requests\Reports\IndexDemandForecastReportRequest;
use App\Http\Resources\Reports\DemandForecastReportCollection;
use App\Models\Warehouse;
use App\Services\Inventory\DemandForecastService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DemandForecastReportController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(
        IndexDemandForecastReportRequest $request,
        IndexDemandForecastReportAction $action,
    ): DemandForecastReportCollection {
        $companyId = $this->activeCompanyId($request);
        $this->ensureWarehouseInScope($request);
        $this->ensureReferencesInScope($request, $companyId);

        $report = $action->report($request, $companyId);
        $paginator = $action->paginate($request, $report['rows']);

        return new DemandForecastReportCollection($paginator, $report['summary']);
    }

    public function export(
        ExportDemandForecastReportRequest $request,
        ExportDemandForecastReportAction $action,
    ): JsonResponse {
        $companyId = $this->activeCompanyId($request);
        $this->ensureWarehouseInScope($request);
        $this->ensureReferencesInScope($request, $companyId);

        return $action->execute($request, ['company_id' => $companyId]);
    }

    private function ensureWarehouseInScope(Request $request): void
    {
        $warehouseId = $request->input('warehouse_id');

        $this->abortUnlessWarehouseInCompanyScope($request, $warehouseId);

        if ($warehouseId === null || $warehouseId === '' || ! is_numeric($warehouseId)) {
            return;
        }

        $scopedBranchId = $this->resolveBranchFromRequest($request);

        if ($scopedBranchId === null) {
            return;
        }

        $warehouse = Warehouse::query()->find((int) $warehouseId, ['id', 'branch_id']);

        if ($warehouse === null) {
            return;
        }

        $warehouseBranchId = $warehouse->branch_id !== null ? (int) $warehouse->branch_id : null;

        if ($warehouseBranchId === null || $warehouseBranchId !== $scopedBranchId) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }
    }

    private function ensureReferencesInScope(Request $request, int $companyId): void
    {
        app(DemandForecastService::class)->assertReferencesVisibleToCompany(
            $request->only(['product_id', 'product_category_id', 'category_id']),
            $companyId,
        );
    }
}
