<?php

namespace App\Http\Controllers;

use App\Actions\Treasury\ExportCashFlowForecastAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Services\Treasury\CashFlowForecastService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Proyeksi arus kas (T3B-PR3, #1047). Cabang di-resolve SEBELUM validasi payload
 * (anti-oracle 422 lintas cabang): cabang lain -> 404.
 */
class CashFlowForecastController extends Controller
{
    use ResolvesBranchScope;

    public function index(Request $request, CashFlowForecastService $service): JsonResponse
    {
        $params = $this->validatedParams($request);

        return response()->json(['data' => $service->forecast($params)]);
    }

    public function export(Request $request, ExportCashFlowForecastAction $action): JsonResponse
    {
        $params = $this->validatedParams($request);

        return $action->execute($params);
    }

    /**
     * @return array{as_of_date: string, horizon_days: int, granularity: string, scenario: string, branch_id: int|null, min_cash_threshold: string}
     */
    private function validatedParams(Request $request): array
    {
        $requestedBranchId = $this->requestedBranchId($request);
        $branchId = $this->resolveBranchScope($requestedBranchId);

        $validated = $request->validate([
            'as_of_date' => ['nullable', 'date_format:Y-m-d'],
            'horizon_days' => ['nullable', 'integer', Rule::in(CashFlowForecastService::HORIZONS)],
            'granularity' => ['nullable', 'string', Rule::in(CashFlowForecastService::GRANULARITIES)],
            'scenario' => ['nullable', 'string', Rule::in(CashFlowForecastService::SCENARIOS)],
            'branch_id' => ['nullable'],
            'min_cash_threshold' => ['nullable', 'string', 'regex:/^\d{1,13}(\.\d{1,2})?\z/'],
        ]);

        return [
            'as_of_date' => $validated['as_of_date'] ?? now()->toDateString(),
            'horizon_days' => (int) ($validated['horizon_days'] ?? CashFlowForecastService::DEFAULT_HORIZON),
            'granularity' => $validated['granularity'] ?? 'weekly',
            'scenario' => $validated['scenario'] ?? CashFlowForecastService::SCENARIO_BASE,
            'branch_id' => $branchId,
            'min_cash_threshold' => $validated['min_cash_threshold'] ?? '0.00',
        ];
    }

    private function requestedBranchId(Request $request): ?int
    {
        $value = $request->input('branch_id');

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) && ! is_int($value)) {
            throw ApiErrorException::translated(422, 'cash_flow_forecast.branch_id_invalid', 'cash_flow_forecast.branch_id_invalid');
        }

        $text = (string) $value;

        if (preg_match('/^[1-9]\d*\z/', $text) !== 1) {
            throw ApiErrorException::translated(422, 'cash_flow_forecast.branch_id_invalid', 'cash_flow_forecast.branch_id_invalid');
        }

        return (int) $text;
    }
}
