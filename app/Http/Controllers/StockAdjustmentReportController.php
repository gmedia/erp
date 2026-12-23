<?php

namespace App\Http\Controllers;

use App\Actions\Reports\ExportStockAdjustmentReportAction;
use App\Actions\Reports\IndexStockAdjustmentReportAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Reports\ExportStockAdjustmentReportRequest;
use App\Http\Requests\Reports\IndexStockAdjustmentReportRequest;
use App\Http\Resources\Reports\StockAdjustmentReportCollection;
use Illuminate\Http\JsonResponse;

class StockAdjustmentReportController extends Controller
{
    use ResolvesCompanyScope;

    public function index(
        IndexStockAdjustmentReportRequest $request,
        IndexStockAdjustmentReportAction $action
    ): StockAdjustmentReportCollection {
        $rows = $action->execute($request, $this->activeCompanyId($request));

        return new StockAdjustmentReportCollection($rows);
    }

    public function export(
        ExportStockAdjustmentReportRequest $request,
        ExportStockAdjustmentReportAction $action
    ): JsonResponse {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }
}
