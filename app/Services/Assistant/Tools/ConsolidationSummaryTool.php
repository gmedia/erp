<?php

namespace App\Services\Assistant\Tools;

use App\Actions\Intercompany\BuildIntercompanyReconciliationAction;
use App\Models\Company;
use App\Models\ConsolidationElimination;
use App\Models\ConsolidationRun;
use App\Models\User;
use App\Services\Consolidation\ConsolidationMath;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Tool F1 Asisten: ringkasan konsolidasi grup multi-entitas (agregat murni, read-only; T4D-PR9, #1116).
 *
 * Mengembalikan jumlah entitas aktif, run konsolidasi terbaru beserta total Aset, Liabilitas,
 * Ekuitas Pengendali, CTA (33000), NCI (34000), laba bersih pengendali/NCI, total eliminasi, dan
 * ringkasan rekonsiliasi pasangan antar perusahaan (cocok vs tidak cocok). Seluruh nominal berasal
 * dari `summary_json` run yang SUDAH dibekukan, diformat dengan BCMath (tanpa cast float).
 *
 * TIDAK pernah memproyeksikan data pribadi (karyawan, email, telepon, NPWP, nama individu): UU PDP.
 * Hanya kode dan nama badan usaha yang muncul.
 *
 * Gerbang ganda: pengguna WAJIB memiliki `view_all_companies` DAN `consolidation_report`, sama seperti
 * rute `routes/api/consolidation.php`. Salah satu saja tidak cukup. {@see self::permissionsAny()} hanya
 * mendaftarkan kedua izin untuk metadata registri; keputusan akses ada di {@see self::authorize()}.
 */
final class ConsolidationSummaryTool extends AbstractAssistantTool
{
    public const REQUIRED_PERMISSIONS = ['view_all_companies', 'consolidation_report'];

    private const DEFAULT_RUN_LIMIT = 5;

    private const MAX_RUN_LIMIT = 10;

    private const SUMMARY_KEYS = [
        'total_assets',
        'total_liabilities',
        'controlling_equity',
        'controlling_cta',
        'controlling_cye',
        'nci_equity',
        'nci_net_income',
        'total_equity_and_nci',
        'balance_diff',
        'total_eliminations',
    ];

    public function __construct(private readonly BuildIntercompanyReconciliationAction $reconciliation) {}

    public function name(): string
    {
        return 'consolidation_summary';
    }

    public function description(): string
    {
        return 'Summarize the multi-entity group consolidation: number of active entities, the most recent '
            . 'consolidation runs with total assets, liabilities, controlling equity, CTA (33000), non-controlling '
            . 'interest (34000), net income attributable to owners and NCI, total eliminations, and how many '
            . 'intercompany pairs reconcile versus mismatch. Returns aggregates only, never personal data.';
    }

    /**
     * @return list<string>
     */
    public function permissionsAny(): array
    {
        return self::REQUIRED_PERMISSIONS;
    }

    public function scopeMode(): string
    {
        return 'none';
    }

    /**
     * Semua izin wajib dimiliki (AND), bukan salah satu.
     */
    public function authorize(User $user): bool
    {
        $employee = $user->employee;

        if ($employee === null) {
            return false;
        }

        foreach (self::REQUIRED_PERMISSIONS as $permission) {
            if (! $employee->hasPermission($permission)) {
                return false;
            }
        }

        return true;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_RUN_LIMIT,
                    'description' => 'Number of most recent consolidation runs to return (default 5, max 10).',
                ],
                'as_of_date' => [
                    'type' => 'string',
                    'description' => 'Intercompany reconciliation cut-off date (YYYY-MM-DD). Defaults to the latest run date, or today when there is no run.',
                ],
            ],
        ];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $limit = $this->resolveLimit($args, self::DEFAULT_RUN_LIMIT, self::MAX_RUN_LIMIT);
        $this->assertAsOfDate($args);

        $runs = ConsolidationRun::query()
            ->with(['parentCompany:id,code,name', 'reportingCurrency:id,code'])
            ->orderByDesc('as_of_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $asOfDate = isset($args['as_of_date']) && is_string($args['as_of_date'])
            ? $args['as_of_date']
            : ($runs->first()?->as_of_date?->toDateString() ?? now()->toDateString());

        $reconciliation = $this->reconciliation->execute($asOfDate, null, null);
        $pairs = $reconciliation['pairs'];
        $mismatchCount = (int) $reconciliation['totals']['mismatch_count'];

        $data = [
            'entities' => [
                'active_count' => Company::query()->where('is_active', true)->count(),
                'total_count' => Company::query()->count(),
            ],
            'consolidation_runs' => $runs->map(fn (ConsolidationRun $run): array => $this->presentRun($run))->values()->all(),
            'latest_run' => $runs->isEmpty() ? null : $this->presentRun($runs->first()),
            'intercompany_reconciliation' => [
                'as_of_date' => $asOfDate,
                'pair_count' => count($pairs),
                'matched_count' => count($pairs) - $mismatchCount,
                'mismatch_count' => $mismatchCount,
                'pairs' => array_slice(array_map(fn (array $pair): array => $this->presentPair($pair), $pairs), 0, ToolInvocationResult::MAX_ROWS),
            ],
        ];

        return new ToolInvocationResult(
            data: $data,
            rowCount: $runs->count() + count($data['intercompany_reconciliation']['pairs']),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function presentRun(ConsolidationRun $run): array
    {
        $summary = is_array($run->summary_json) ? $run->summary_json : [];
        $totals = [];

        foreach (self::SUMMARY_KEYS as $key) {
            $totals[$key] = $this->money($summary[$key] ?? null);
        }

        $eliminations = ConsolidationElimination::query()
            ->where('consolidation_run_id', $run->id)
            ->selectRaw('is_automatic, COUNT(*) as elimination_count')
            ->groupBy('is_automatic')
            ->pluck('elimination_count', 'is_automatic');

        return [
            'run_number' => (string) $run->run_number,
            'ulid' => (string) $run->ulid,
            'as_of_date' => $run->as_of_date->toDateString(),
            'status' => (string) $run->status,
            'parent_company_code' => $run->parentCompany->code,
            'reporting_currency_code' => $run->reportingCurrency->code,
            'entity_count' => count($run->rate_snapshots),
            'totals' => [
                'total_assets' => $totals['total_assets'],
                'total_liabilities' => $totals['total_liabilities'],
                'controlling_equity' => $totals['controlling_equity'],
                'cta_33000' => $totals['controlling_cta'],
                'nci_34000' => $totals['nci_equity'],
                'net_income_controlling' => $totals['controlling_cye'],
                'net_income_nci' => $totals['nci_net_income'],
                'total_equity_and_nci' => $totals['total_equity_and_nci'],
                'balance_diff' => $totals['balance_diff'],
                'total_eliminations' => $totals['total_eliminations'],
            ],
            'elimination_counts' => [
                'automatic' => (int) ($eliminations[1] ?? 0),
                'manual' => (int) ($eliminations[0] ?? 0),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $pair
     * @return array<string, mixed>
     */
    private function presentPair(array $pair): array
    {
        return [
            'source_company_code' => $pair['source_company']['code'] ?? null,
            'target_company_code' => $pair['target_company']['code'] ?? null,
            'transactions_count' => (int) $pair['transactions_count'],
            'status' => (string) $pair['status'],
            'receivable_payable_variance' => $this->money($pair['receivable_payable']['variance'] ?? null),
            'revenue_expense_variance' => $this->money($pair['revenue_expense']['variance'] ?? null),
        ];
    }

    /**
     * Nominal string desimal 2 digit lewat BCMath; nilai kosong atau non-numerik menjadi 0.00.
     */
    private function money(mixed $value): string
    {
        if (! is_string($value) && ! is_int($value)) {
            return '0.00';
        }

        $string = (string) $value;

        // Regex ketat: tolak notasi ilmiah agar BCMath tidak menerima masukan tak terduga.
        return preg_match('/\A-?\d+(\.\d+)?\z/', $string) === 1 ? ConsolidationMath::add($string, '0') : '0.00';
    }

    /**
     * @param  array<string, mixed>  $args
     *
     * @throws ValidationException bila as_of_date bukan tanggal YYYY-MM-DD yang valid
     */
    private function assertAsOfDate(array $args): void
    {
        $validator = Validator::make($args, [
            'as_of_date' => ['sometimes', 'nullable', 'string', 'date_format:Y-m-d'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }
    }
}
