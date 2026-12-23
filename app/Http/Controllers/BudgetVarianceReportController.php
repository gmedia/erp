<?php

namespace App\Http\Controllers;

use App\Exports\BudgetVarianceExport;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Budgets\BudgetVarianceReportRequest;
use App\Models\Budget;
use App\Services\BudgetVarianceService;
use App\Support\ExportStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class BudgetVarianceReportController extends Controller
{
    use ResolvesCompanyScope;

    public function __construct(
        private BudgetVarianceService $varianceService,
    ) {}

    public function index(BudgetVarianceReportRequest $request): JsonResponse
    {
        $budget = $this->selectedBudget($request);

        $varianceData = $this->varianceService->calculateVariance($budget);
        $summary = $this->varianceService->calculateSummary($varianceData);

        if ($request->filled('status')) {
            $varianceData = $varianceData->where('status', $request->validated('status'))->values();
        }

        if ($request->filled('account_type')) {
            $varianceData = $varianceData->where('account_type', $request->validated('account_type'))->values();
        }

        return response()->json([
            'data' => $varianceData->values()->all(),
            'summary' => $summary,
            'meta' => [
                'budget_id' => $budget->id,
                'budget_name' => $budget->name,
                'fiscal_year_id' => $budget->fiscal_year_id,
            ],
        ]);
    }

    public function export(BudgetVarianceReportRequest $request): JsonResponse
    {
        $varianceData = $this->varianceService->calculateVariance($this->selectedBudget($request));

        $filename = 'budget_variance_' . now()->format('Y-m-d_H-i-s') . '_' . Str::ulid() . '.xlsx';
        $filePath = 'exports/' . $filename;

        ExportStorage::store(new BudgetVarianceExport($varianceData), $filePath);

        return response()->json([
            'url' => ExportStorage::url($filePath),
            'filename' => $filename,
        ]);
    }

    private function selectedBudget(BudgetVarianceReportRequest $request): Budget
    {
        $budget = Budget::with('lines.account')->findOrFail($request->validated('budget_id'));
        $this->abortUnlessCompanyInScope($request, $budget->company_id);

        return $budget;
    }
}
