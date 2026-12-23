<?php

namespace App\Http\Controllers;

use App\Actions\Reports\ExportApPaymentHistoryReportAction;
use App\Actions\Reports\IndexApPaymentHistoryReportAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Reports\ExportApPaymentHistoryReportRequest;
use App\Http\Requests\Reports\IndexApPaymentHistoryReportRequest;
use App\Http\Resources\Reports\ApPaymentHistoryReportCollection;
use Illuminate\Http\JsonResponse;

class ApPaymentHistoryReportController extends Controller
{
    use ResolvesCompanyScope;

    public function index(
        IndexApPaymentHistoryReportRequest $request,
        IndexApPaymentHistoryReportAction $action
    ): ApPaymentHistoryReportCollection {
        $companyId = $this->activeCompanyId($request);
        $rows = $action->execute($request, $companyId);

        return new ApPaymentHistoryReportCollection($rows, $action->summarize($request, $companyId));
    }

    public function export(
        ExportApPaymentHistoryReportRequest $request,
        ExportApPaymentHistoryReportAction $action
    ): JsonResponse {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }
}
