<?php

namespace App\Http\Controllers;

use App\Actions\Reports\ExportPurchaseHistoryReportAction;
use App\Actions\Reports\IndexPurchaseHistoryReportAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Reports\ExportPurchaseHistoryReportRequest;
use App\Http\Requests\Reports\IndexPurchaseHistoryReportRequest;
use App\Http\Resources\Reports\PurchaseHistoryReportCollection;
use Illuminate\Http\JsonResponse;

class PurchaseHistoryReportController extends Controller
{
    use ResolvesCompanyScope;

    public function index(
        IndexPurchaseHistoryReportRequest $request,
        IndexPurchaseHistoryReportAction $action
    ): PurchaseHistoryReportCollection {
        $companyId = $this->activeCompanyId($request);
        $rows = $action->execute($request, $companyId);

        return new PurchaseHistoryReportCollection($rows, $action->summarize($request, $companyId));
    }

    public function export(
        ExportPurchaseHistoryReportRequest $request,
        ExportPurchaseHistoryReportAction $action
    ): JsonResponse {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }
}
