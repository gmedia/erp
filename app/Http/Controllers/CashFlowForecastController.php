<?php

namespace App\Http\Controllers;

use App\Actions\Treasury\ExportCashFlowForecastAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Services\Treasury\CashFlowForecastService;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Proyeksi arus kas (T3B-PR3, #1047). Cabang di-resolve SEBELUM validasi payload
 * (anti-oracle 422 lintas cabang): cabang lain -> 403 (strict).
 */
class CashFlowForecastController extends Controller
{
    use ResolvesCompanyScope;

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
     * @return array{as_of_date: string, horizon_days: int, granularity: string, scenario: string, branch_id: int|null, company_id: int, min_cash_threshold: string, format: string}
     */
    private function validatedParams(Request $request): array
    {
        // Strict: cabang lain -> 403; tanpa employment aktif & tanpa `view_all_branches` -> 403 (bukan data seluruh perusahaan).
        // Perusahaan aktif (#1181): view_all_branches tanpa view_all_companies tetap terkunci pada perusahaannya.
        $companyId = $this->activeCompanyId($request);

        $branchId = app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            $this->requestedBranchId($request),
            strict: true,
            companyId: $companyId,
        );

        $validated = $request->validate([
            'as_of_date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d'],
            'horizon_days' => ['bail', 'nullable', 'integer', Rule::in(CashFlowForecastService::HORIZONS)],
            'granularity' => ['bail', 'nullable', 'string', Rule::in(CashFlowForecastService::GRANULARITIES)],
            'scenario' => ['bail', 'nullable', 'string', Rule::in(CashFlowForecastService::SCENARIOS)],
            'branch_id' => ['nullable'],
            'min_cash_threshold' => ['bail', 'nullable', 'string', 'regex:/\A\d{1,13}(\.\d{1,2})?\z/'],
            'format' => ['bail', 'nullable', 'string', Rule::in(['xlsx', 'csv'])],
        ]);

        return [
            'as_of_date' => $validated['as_of_date'] ?? now()->toDateString(),
            'horizon_days' => (int) ($validated['horizon_days'] ?? CashFlowForecastService::DEFAULT_HORIZON),
            'granularity' => $validated['granularity'] ?? 'weekly',
            'scenario' => $validated['scenario'] ?? CashFlowForecastService::SCENARIO_BASE,
            'branch_id' => $branchId,
            'company_id' => $companyId,
            'min_cash_threshold' => $validated['min_cash_threshold'] ?? '0.00',
            'format' => $validated['format'] ?? 'xlsx',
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

        if (preg_match('/\A[1-9]\d*\z/', $text) !== 1) {
            throw ApiErrorException::translated(422, 'cash_flow_forecast.branch_id_invalid', 'cash_flow_forecast.branch_id_invalid');
        }

        return (int) $text;
    }
}
