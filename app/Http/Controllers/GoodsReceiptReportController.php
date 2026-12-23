<?php

namespace App\Http\Controllers;

use App\Actions\Reports\ExportGoodsReceiptReportAction;
use App\Actions\Reports\IndexGoodsReceiptReportAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Reports\ExportGoodsReceiptReportRequest;
use App\Http\Requests\Reports\IndexGoodsReceiptReportRequest;
use App\Http\Resources\Reports\GoodsReceiptReportCollection;
use Illuminate\Http\JsonResponse;

class GoodsReceiptReportController extends Controller
{
    use ResolvesCompanyScope;

    public function index(
        IndexGoodsReceiptReportRequest $request,
        IndexGoodsReceiptReportAction $action
    ): GoodsReceiptReportCollection {
        $companyId = $this->activeCompanyId($request);
        $rows = $action->execute($request, $companyId);

        return new GoodsReceiptReportCollection($rows, $action->summarize($request, $companyId));
    }

    public function export(
        ExportGoodsReceiptReportRequest $request,
        ExportGoodsReceiptReportAction $action
    ): JsonResponse {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }
}
