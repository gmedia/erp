<?php

namespace App\Http\Controllers;

use App\Actions\Reports\ExportApAgingReportAction;
use App\Actions\Reports\IndexApAgingReportAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Reports\ExportApAgingReportRequest;
use App\Http\Requests\Reports\IndexApAgingReportRequest;
use App\Http\Resources\Reports\ApAgingReportCollection;
use Illuminate\Http\JsonResponse;

class ApAgingReportController extends Controller
{
    use ResolvesCompanyScope;

    public function index(
        IndexApAgingReportRequest $request,
        IndexApAgingReportAction $action
    ): ApAgingReportCollection {
        $companyId = $this->activeCompanyId($request);
        $rows = $action->execute($request, $companyId);

        return new ApAgingReportCollection($rows, $action->summarize($request, $companyId));
    }

    public function export(
        ExportApAgingReportRequest $request,
        ExportApAgingReportAction $action
    ): JsonResponse {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }
}
