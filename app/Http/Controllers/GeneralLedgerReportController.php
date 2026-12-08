<?php

namespace App\Http\Controllers;

use App\Actions\Reports\ExportGeneralLedgerReportAction;
use App\Actions\Reports\GetGeneralLedgerReportAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Reports\GeneralLedgerReportRequest;
use Illuminate\Http\JsonResponse;

class GeneralLedgerReportController extends Controller
{
    use ResolvesCompanyScope;

    public function index(GeneralLedgerReportRequest $request, GetGeneralLedgerReportAction $action): JsonResponse
    {
        $filters = [...$request->validated(), 'company_id' => $this->activeCompanyId($request)];
        $rows = $action->execute($filters);

        $perPage = (int) ($filters['per_page'] ?? 15);
        $total = $rows->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min((int) ($filters['page'] ?? 1), $lastPage);
        $items = $rows->forPage($page, $perPage)->values();
        $lastRow = $rows->last();
        $closingBalance = is_array($lastRow) ? ($lastRow['running_balance'] ?? 0) : 0;

        return response()->json([
            'data' => $items,
            'summary' => [
                'total_debit' => round((float) $rows->sum('debit'), 2),
                'total_credit' => round((float) $rows->sum('credit'), 2),
                'closing_balance' => round((float) $closingBalance, 2),
            ],
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
                'from' => $total === 0 ? 0 : ($page - 1) * $perPage + 1,
                'to' => $total === 0 ? 0 : min($total, $page * $perPage),
            ],
        ]);
    }

    public function export(GeneralLedgerReportRequest $request, ExportGeneralLedgerReportAction $action): JsonResponse
    {
        return $action->execute([...$request->validated(), 'company_id' => $this->activeCompanyId($request)]);
    }
}
