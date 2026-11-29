<?php

namespace App\Http\Controllers;

use App\Actions\Reports\ExportGeneralLedgerReportAction;
use App\Actions\Reports\GetGeneralLedgerReportAction;
use App\Http\Requests\Reports\GeneralLedgerReportRequest;
use Illuminate\Http\JsonResponse;

class GeneralLedgerReportController extends Controller
{
    public function index(GeneralLedgerReportRequest $request, GetGeneralLedgerReportAction $action): JsonResponse
    {
        $filters = $request->validated();
        $rows = $action->execute($filters);

        $perPage = (int) ($filters['per_page'] ?? 15);
        $total = $rows->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min((int) ($filters['page'] ?? 1), $lastPage);
        $items = $rows->forPage($page, $perPage)->values();

        return response()->json([
            'data' => $items,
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
        return $action->execute($request->validated());
    }
}
