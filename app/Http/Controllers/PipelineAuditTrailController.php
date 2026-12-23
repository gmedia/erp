<?php

namespace App\Http\Controllers;

use App\Actions\PipelineAuditTrail\ExportPipelineAuditTrailAction;
use App\Actions\PipelineAuditTrail\IndexPipelineAuditTrailAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\PipelineAuditTrail\ExportPipelineAuditTrailRequest;
use App\Http\Requests\PipelineAuditTrail\IndexPipelineAuditTrailRequest;
use App\Http\Resources\PipelineAuditTrail\PipelineAuditTrailCollection;
use Illuminate\Http\JsonResponse;

class PipelineAuditTrailController extends Controller
{
    use ResolvesCompanyScope;

    /**
     * Display the Pipeline Audit Trail page.
     */
    public function index(
        IndexPipelineAuditTrailRequest $request,
        IndexPipelineAuditTrailAction $action
    ): PipelineAuditTrailCollection {
        $logs = $action->execute($request, $this->activeCompanyId($request));

        return new PipelineAuditTrailCollection($logs);
    }

    /**
     * Export the Pipeline Audit Trail to Excel/CSV.
     */
    public function export(
        ExportPipelineAuditTrailRequest $request,
        ExportPipelineAuditTrailAction $action
    ): JsonResponse {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }
}
