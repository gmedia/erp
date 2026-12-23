<?php

namespace App\Http\Controllers;

use App\Actions\Reports\ExportApOutstandingReportAction;
use App\Actions\Reports\IndexApOutstandingReportAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Reports\ExportApOutstandingReportRequest;
use App\Http\Requests\Reports\IndexApOutstandingReportRequest;
use App\Http\Resources\Reports\ApOutstandingReportCollection;
use Illuminate\Http\JsonResponse;

class ApOutstandingReportController extends Controller
{
    use ResolvesCompanyScope;

    public function index(
        IndexApOutstandingReportRequest $request,
        IndexApOutstandingReportAction $action
    ): ApOutstandingReportCollection {
        $companyId = $this->activeCompanyId($request);
        $rows = $action->execute($request, $companyId);

        return new ApOutstandingReportCollection($rows, $action->summarize($request, $companyId));
    }

    public function export(
        ExportApOutstandingReportRequest $request,
        ExportApOutstandingReportAction $action
    ): JsonResponse {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }
}
