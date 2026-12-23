<?php

namespace App\Http\Controllers;

use App\Actions\Reports\ExportInventoryValuationReportAction;
use App\Actions\Reports\IndexInventoryValuationReportAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Reports\ExportInventoryValuationReportRequest;
use App\Http\Requests\Reports\IndexInventoryValuationReportRequest;
use App\Http\Resources\Reports\InventoryValuationReportCollection;
use Illuminate\Http\JsonResponse;

class InventoryValuationReportController extends Controller
{
    use ResolvesCompanyScope;

    public function index(
        IndexInventoryValuationReportRequest $request,
        IndexInventoryValuationReportAction $action
    ): InventoryValuationReportCollection {
        $companyId = $this->activeCompanyId($request);
        $valuations = $action->execute($request, $companyId);

        return new InventoryValuationReportCollection($valuations, [
            'in_transit' => $action->inTransitSummary($request, $companyId),
        ]);
    }

    public function export(
        ExportInventoryValuationReportRequest $request,
        ExportInventoryValuationReportAction $action
    ): JsonResponse {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }
}
