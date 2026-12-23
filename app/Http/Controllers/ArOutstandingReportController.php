<?php

namespace App\Http\Controllers;

use App\Actions\Reports\ExportArOutstandingReportAction;
use App\Actions\Reports\IndexArOutstandingReportAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Reports\ExportArOutstandingReportRequest;
use App\Http\Requests\Reports\IndexArOutstandingReportRequest;
use App\Http\Resources\Reports\ArOutstandingReportCollection;
use Illuminate\Http\JsonResponse;

class ArOutstandingReportController extends Controller
{
    use ResolvesCompanyScope;

    public function index(
        IndexArOutstandingReportRequest $request,
        IndexArOutstandingReportAction $action
    ): ArOutstandingReportCollection {
        $companyId = $this->activeCompanyId($request);
        $rows = $action->execute($request, $companyId);

        return new ArOutstandingReportCollection($rows, $action->summarize($request, $companyId));
    }

    public function export(
        ExportArOutstandingReportRequest $request,
        ExportArOutstandingReportAction $action
    ): JsonResponse {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }
}
