<?php

namespace App\Services\Assistant\Tools;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\User;
use App\Services\Assistant\Tools\Concerns\ResolvesAssistantBranchScope;
use App\Services\Treasury\CashFlowForecastService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Tool Asisten: ringkasan proyeksi arus kas (agregat murni, read-only, T3B-PR5, #1060).
 *
 * Mengembalikan saldo awal, total kas masuk/keluar, saldo akhir, jumlah bucket shortfall, dan ringkasan
 * enam bucket pertama. TIDAK pernah memproyeksikan daftar item sumber (referensi dokumen, nama
 * pelanggan/pemasok, gaji, klaim karyawan): hanya angka agregat per bucket dan per jenis sumber.
 */
final class CashFlowForecastTool extends AbstractAssistantTool
{
    use ResolvesAssistantBranchScope;

    /** Jumlah bucket yang diringkas pada hasil (menjaga ukuran respons ke model tetap kecil). */
    private const MAX_BUCKETS = 6;

    public function __construct(private readonly CashFlowForecastService $forecasts) {}

    public function name(): string
    {
        return 'cash_flow_forecast';
    }

    public function description(): string
    {
        return 'Summarize the projected cash flow for a horizon (30, 60, 90 or 180 days) and scenario '
            . '(base, optimistic, pessimistic): opening balance, total projected inflows and outflows, closing '
            . 'balance, number of shortfall buckets and a summary of the first six buckets. Returns aggregates '
            . 'only, never individual transactions, counterparties or employee data.';
    }

    public function permissionsAny(): array
    {
        return ['cash_flow_forecast_report'];
    }

    public function scopeMode(): string
    {
        return 'branch';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'horizon_days' => [
                    'type' => 'integer',
                    'enum' => CashFlowForecastService::HORIZONS,
                    'description' => 'Forecast horizon in days. Defaults to 90.',
                ],
                'scenario' => [
                    'type' => 'string',
                    'enum' => CashFlowForecastService::SCENARIOS,
                    'description' => 'Forecast scenario. Defaults to base.',
                ],
                'branch_id' => $this->branchIdProperty(),
            ],
        ];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $this->validateArguments($args);

        $branchId = $this->resolveStrictBranch($user, isset($args['branch_id']) ? (int) $args['branch_id'] : null);

        $forecast = $this->forecasts->forecast([
            'as_of_date' => now()->toDateString(),
            'horizon_days' => (int) ($args['horizon_days'] ?? CashFlowForecastService::DEFAULT_HORIZON),
            'granularity' => 'weekly',
            'scenario' => (string) ($args['scenario'] ?? CashFlowForecastService::SCENARIO_BASE),
            'branch_id' => $branchId,
            // Murni dari $user (tanpa request() global): tool juga berjalan di queue worker.
            'company_id' => app(CompanyScopeResolver::class)->userCompanyId($user) ?? app(CompanyScopeResolver::class)->defaultCompanyId(),
        ]);

        $buckets = $forecast['buckets'];
        $totalInflows = '0.00';
        $totalOutflows = '0.00';
        $shortfallCount = 0;

        foreach ($buckets as $bucket) {
            $totalInflows = bcadd($totalInflows, $bucket['inflows'], CashFlowForecastService::SCALE);
            $totalOutflows = bcadd($totalOutflows, $bucket['outflows'], CashFlowForecastService::SCALE);
            $shortfallCount += $bucket['is_shortfall'] ? 1 : 0;
        }

        $last = $buckets === [] ? null : $buckets[array_key_last($buckets)];
        $summary = array_map(
            static fn (array $bucket): array => [
                'label' => $bucket['label'],
                'period_start' => $bucket['period_start'],
                'period_end' => $bucket['period_end'],
                'inflows' => $bucket['inflows'],
                'outflows' => $bucket['outflows'],
                'closing_balance' => $bucket['closing_balance'],
                'is_shortfall' => $bucket['is_shortfall'],
                'by_source' => $bucket['by_source'],
            ],
            array_slice($buckets, 0, self::MAX_BUCKETS),
        );

        $data = [
            'as_of_date' => $forecast['as_of_date'],
            'horizon_days' => $forecast['horizon_days'],
            'scenario' => $forecast['scenario'],
            'currency' => $forecast['currency'],
            'branch_id' => $branchId,
            'opening_balance' => $forecast['opening_cash_balance'],
            'total_inflows' => $totalInflows,
            'total_outflows' => $totalOutflows,
            'closing_balance' => $last['closing_balance'] ?? $forecast['opening_cash_balance'],
            'shortfall_bucket_count' => $shortfallCount,
            'bucket_count' => count($buckets),
            'buckets' => array_values($summary),
            'report_url' => '/reports/cash-flow-forecast',
        ];

        return new ToolInvocationResult(
            data: $data,
            rowCount: count($summary),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * ToolRegistry hanya memeriksa tipe dan enum dasar; validasi ulang di sini agar aman dipanggil langsung.
     *
     * @param  array<string, mixed>  $args
     *
     * @throws ValidationException bila horizon/scenario tidak valid atau branch_id bukan integer positif
     */
    private function validateArguments(array $args): void
    {
        // 'integer:strict' menolak boolean/array/string numerik (bukan dikonversi diam-diam ke 1).
        $validator = Validator::make($args, [
            'branch_id' => ['bail', 'sometimes', 'nullable', 'integer:strict', 'min:1'],
            'horizon_days' => ['bail', 'sometimes', 'nullable', 'integer:strict', Rule::in(CashFlowForecastService::HORIZONS)],
            'scenario' => ['bail', 'sometimes', 'nullable', 'string', Rule::in(CashFlowForecastService::SCENARIOS)],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }
    }
}
