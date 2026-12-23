<?php

namespace App\Http\Controllers;

use App\Actions\Reports\ExportArAgingReportAction;
use App\Actions\Reports\IndexArAgingReportAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Reports\ExportArAgingReportRequest;
use App\Http\Requests\Reports\IndexArAgingReportRequest;
use App\Http\Resources\Reports\ArAgingReportCollection;
use Illuminate\Http\JsonResponse;

class ArAgingReportController extends Controller
{
    use ResolvesCompanyScope;

    public function index(
        IndexArAgingReportRequest $request,
        IndexArAgingReportAction $action
    ): ArAgingReportCollection {
        $companyId = $this->activeCompanyId($request);
        $rows = $action->execute($request, $companyId);

        return new ArAgingReportCollection($rows, $action->summarize($request, $companyId));
    }

    public function export(
        ExportArAgingReportRequest $request,
        ExportArAgingReportAction $action
    ): JsonResponse {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }
}
