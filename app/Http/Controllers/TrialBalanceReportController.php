<?php

namespace App\Http\Controllers;

use App\Actions\Reports\ExportTrialBalanceReportAction;
use App\Actions\Reports\GetTrialBalanceReportAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Reports\TrialBalanceReportRequest;
use Illuminate\Http\JsonResponse;

class TrialBalanceReportController extends Controller
{
    use ResolvesCompanyScope;

    public function index(TrialBalanceReportRequest $request, GetTrialBalanceReportAction $action): JsonResponse
    {
        $filters = [...$request->validated(), 'company_id' => $this->activeCompanyId($request)];
        $report = $action->execute($filters);

        $rows = collect($report['data']);
        $perPage = (int) ($filters['per_page'] ?? 15);
        $total = $rows->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min((int) ($filters['page'] ?? 1), $lastPage);

        return response()->json([
            'data' => $rows->forPage($page, $perPage)->values(),
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
                'from' => $total === 0 ? 0 : ($page - 1) * $perPage + 1,
                'to' => $total === 0 ? 0 : min($total, $page * $perPage),
            ],
            'summary' => $report['summary'],
        ]);
    }

    public function export(TrialBalanceReportRequest $request, ExportTrialBalanceReportAction $action): JsonResponse
    {
        return $action->execute([...$request->validated(), 'company_id' => $this->activeCompanyId($request)]);
    }
}
