<?php

namespace App\Console\Commands;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\PeriodClosing;
use App\Services\Accounting\GlPeriodicBalanceRollupService;
use App\Support\Accounting\BookQueryScope;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Verifikasi skala GL 50 juta baris (T9C-PR2, #1694).
 *
 * Perintah ini hanya-baca (read-only): memeriksa keberadaan indeks covering,
 * memilih indeks pada EXPLAIN, membandingkan rollup periode tertutup terhadap
 * buku besar mentah dalam BCMath skala 2, dan mengukur anggaran memori streaming
 * keyset 3-tuple. Tidak ada mutasi data pada mode default.
 */
class RunScaleBenchmarkCommand extends Command
{
    private const INDEX_ENTRY_COVERING = 'jel_entry_branch_acct_dc_cov_idx';

    private const INDEX_ACCOUNT_COVERING = 'jel_acct_entry_id_branch_dc_cov_idx';

    private const INDEX_STOCK_CURSOR = 'sm_company_prod_date_id_cursor_idx';

    protected $signature = 'erp:scale-benchmark
        {--company-id= : Target company ID (defaults to default company)}
        {--fiscal-year-id= : Target fiscal year ID}
        {--book-code=STATUTORY : Book code to benchmark}
        {--batch-size=500 : Keyset cursor batch size}
        {--max-batches=20 : Maximum cursor batches to stream}
        {--memory-cap-mb=64 : Maximum allowed memory delta in MB}
        {--json : Emit machine-readable JSON summary}';

    protected $description = 'Verifikasi indeks covering, paritas rollup BCMath 0.00, dan anggaran memori streaming keyset GL skala 50 juta baris.';

    private static function normalizeDecimal(mixed $value): string
    {
        return bcadd('0.00', (string) ($value ?? '0'), 2);
    }

    public function handle(GlPeriodicBalanceRollupService $rollupService): int
    {
        $companyId = $this->resolveCompanyId();

        if ($companyId === null) {
            return self::FAILURE;
        }

        $fiscalYear = $this->resolveFiscalYear();

        if ($fiscalYear === null) {
            return self::FAILURE;
        }

        $batchSize = $this->positiveIntOption('batch-size', 500);

        if ($batchSize === null) {
            return self::FAILURE;
        }

        $maxBatches = $this->positiveIntOption('max-batches', 20);

        if ($maxBatches === null) {
            return self::FAILURE;
        }

        $memoryCapMb = $this->memoryCapOption();

        if ($memoryCapMb === null) {
            return self::FAILURE;
        }

        $bookCode = BookQueryScope::normalizeBookCode((string) $this->option('book-code'));

        try {
            $indexCheck = $this->checkCoveringIndexes($companyId, $fiscalYear, $bookCode, $batchSize);
            $parityCheck = $this->checkRollupParity($companyId, (int) $fiscalYear->id, $bookCode, $rollupService);
            $streamCheck = $this->streamKeysetPages(
                $companyId,
                (int) $fiscalYear->id,
                $bookCode,
                $batchSize,
                $maxBatches,
                $memoryCapMb,
            );
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $overallOk = $indexCheck['ok'] && $parityCheck['ok'] && $streamCheck['ok'];

        $summary = [
            'company_id' => $companyId,
            'fiscal_year_id' => (int) $fiscalYear->id,
            'book_code' => $bookCode,
            'batch_size' => $batchSize,
            'max_batches' => $maxBatches,
            'memory_cap_mb' => $memoryCapMb,
            'indexes_ok' => $indexCheck['ok'],
            'explain' => $indexCheck['explain'],
            'parity_ok' => $parityCheck['ok'],
            'max_drift' => $parityCheck['max_drift'],
            'drift' => $parityCheck['max_drift'],
            'checked_periods' => $parityCheck['checked_periods'],
            'memory_ok' => $streamCheck['ok'],
            'peak_delta_mb' => $streamCheck['peak_delta_mb'],
            'peak_delta_bytes' => $streamCheck['peak_delta_bytes'],
            'streamed_rows' => $streamCheck['streamed_rows'],
            'batches' => $streamCheck['batches'],
            'status' => $overallOk ? 'ok' : 'failed',
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode(
                $summary,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ));
        } else {
            $this->renderSummary($summary);
        }

        return $overallOk ? self::SUCCESS : self::FAILURE;
    }

    private function resolveCompanyId(): ?int
    {
        $raw = $this->option('company-id');

        if ($raw === null || $raw === '') {
            $companyId = app(CompanyScopeResolver::class)->defaultCompanyId();

            if ($companyId === null) {
                $this->error('Perusahaan default tidak ditemukan. Sediakan --company-id.');

                return null;
            }

            return $companyId;
        }

        $trimmed = trim((string) $raw);

        if (! ctype_digit($trimmed)) {
            $this->error('Opsi --company-id harus bilangan bulat positif.');

            return null;
        }

        $companyId = (int) $trimmed;

        if (! Company::query()->whereKey($companyId)->exists()) {
            $this->error("Perusahaan {$companyId} tidak ditemukan.");

            return null;
        }

        return $companyId;
    }

    private function resolveFiscalYear(): ?FiscalYear
    {
        $raw = $this->option('fiscal-year-id');

        if ($raw !== null && $raw !== '') {
            $trimmed = trim((string) $raw);

            if (! ctype_digit($trimmed)) {
                $this->error('Opsi --fiscal-year-id harus bilangan bulat positif.');

                return null;
            }

            $fiscalYear = FiscalYear::query()->find((int) $trimmed);

            if (! $fiscalYear instanceof FiscalYear) {
                $this->error("Tahun fiskal {$trimmed} tidak ditemukan.");

                return null;
            }

            return $fiscalYear;
        }

        $today = now()->toDateString();

        $fiscalYear = FiscalYear::query()
            ->where('start_date', '<=', $today)
            ->where('end_date', '>=', $today)
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->first();

        if ($fiscalYear instanceof FiscalYear) {
            return $fiscalYear;
        }

        $fiscalYear = FiscalYear::query()
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->first();

        if (! $fiscalYear instanceof FiscalYear) {
            $this->error('Tahun fiskal tidak ditemukan. Sediakan --fiscal-year-id.');

            return null;
        }

        return $fiscalYear;
    }

    private function positiveIntOption(string $name, int $default): ?int
    {
        $raw = $this->option($name);

        if ($raw === null || $raw === '') {
            return $default;
        }

        $trimmed = trim((string) $raw);

        if (! ctype_digit($trimmed) || (int) $trimmed < 1) {
            $this->error("Opsi --{$name} harus bilangan bulat positif.");

            return null;
        }

        return (int) $trimmed;
    }

    private function memoryCapOption(): ?float
    {
        $raw = $this->option('memory-cap-mb');

        if ($raw === null || $raw === '') {
            return 64.0;
        }

        if (! is_numeric($raw)) {
            $this->error('Opsi --memory-cap-mb harus berupa angka.');

            return null;
        }

        return max(0.0, (float) $raw);
    }

    /**
     * @return array{ok: bool, explain: array<string, mixed>}
     */
    private function checkCoveringIndexes(
        int $companyId,
        FiscalYear $fiscalYear,
        string $bookCode,
        int $batchSize,
    ): array {
        $journalTableExists = Schema::hasTable('journal_entry_lines');
        $stockTableExists = Schema::hasTable('stock_movements');

        $indexes = [
            self::INDEX_ENTRY_COVERING => $journalTableExists
                && Schema::hasIndex('journal_entry_lines', self::INDEX_ENTRY_COVERING),
            self::INDEX_ACCOUNT_COVERING => $journalTableExists
                && Schema::hasIndex('journal_entry_lines', self::INDEX_ACCOUNT_COVERING),
            self::INDEX_STOCK_CURSOR => $stockTableExists
                && Schema::hasIndex('stock_movements', self::INDEX_STOCK_CURSOR),
        ];

        $startDate = Carbon::parse($fiscalYear->start_date)->toDateString();
        $endDate = Carbon::parse($fiscalYear->end_date)->toDateString();

        $tbQuery = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entries.fiscal_year_id', $fiscalYear->id)
            ->where('journal_entries.status', 'posted')
            ->where('journal_entries.entry_date', '>=', $startDate)
            ->where('journal_entries.entry_date', '<=', $endDate)
            ->tap(static fn ($inner) => CompanyQueryScope::applyColumn(
                $inner,
                'journal_entries.company_id',
                $companyId,
            ))
            ->tap(static fn ($inner) => BookQueryScope::apply(
                $inner,
                'journal_entries.book_code',
                $companyId,
                $bookCode,
            ))
            ->groupBy('journal_entry_lines.account_id')
            ->select('journal_entry_lines.account_id')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) AS debit_total')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.credit), 0) AS credit_total');

        $tbRows = DB::select('EXPLAIN ' . $tbQuery->toSql(), $tbQuery->getBindings());

        $keysetQuery = $this->baseKeysetQuery($companyId, (int) $fiscalYear->id, $bookCode);
        $this->applyKeysetCursor($keysetQuery, '1970-01-01', 0, 0);
        $keysetQuery
            ->orderBy('journal_entries.entry_date')
            ->orderBy('journal_entries.id')
            ->orderBy('journal_entry_lines.id')
            ->limit($batchSize + 1)
            ->select($this->keysetColumns());

        $keysetRows = DB::select('EXPLAIN ' . $keysetQuery->toSql(), $keysetQuery->getBindings());

        $coveringIndexes = [self::INDEX_ENTRY_COVERING, self::INDEX_ACCOUNT_COVERING];
        $tbExplain = $this->evaluateExplain($tbRows, $coveringIndexes);
        $keysetExplain = $this->evaluateExplain($keysetRows, $coveringIndexes);

        $allIndexesPresent = ! in_array(false, $indexes, true);
        $ok = $allIndexesPresent
            && $tbExplain['index_available']
            && $keysetExplain['index_available'];

        return [
            'ok' => $ok,
            'explain' => [
                'indexes' => $indexes,
                'tb_aggregation' => $tbExplain,
                'keyset_cursor' => $keysetExplain,
            ],
        ];
    }

    /**
     * @param  array<int, object>  $rows
     * @param  list<string>  $expectedIndexes
     * @return array{
     *     key: string|null,
     *     possible_keys: string,
     *     type: string|null,
     *     index_available: bool,
     *     expected_indexes: list<string>
     * }
     */
    private function evaluateExplain(array $rows, array $expectedIndexes): array
    {
        $lineRow = null;

        foreach ($rows as $row) {
            if ((string) ($row->table ?? '') === 'journal_entry_lines') {
                $lineRow = $row;

                break;
            }
        }

        $selectedKey = $lineRow !== null && isset($lineRow->key)
            ? (string) $lineRow->key
            : null;
        $possibleKeys = $lineRow !== null && isset($lineRow->possible_keys)
            ? (string) $lineRow->possible_keys
            : '';
        $type = $lineRow !== null && isset($lineRow->type)
            ? (string) $lineRow->type
            : null;

        $possible = array_map('trim', explode(',', $possibleKeys));
        $indexAvailable = ($selectedKey !== null && in_array($selectedKey, $expectedIndexes, true))
            || array_intersect($expectedIndexes, $possible) !== [];

        return [
            'key' => $selectedKey,
            'possible_keys' => $possibleKeys,
            'type' => $type,
            'index_available' => $indexAvailable,
            'expected_indexes' => $expectedIndexes,
        ];
    }

    private function baseKeysetQuery(int $companyId, int $fiscalYearId, string $bookCode): QueryBuilder
    {
        return DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entries.fiscal_year_id', $fiscalYearId)
            ->where('journal_entries.status', 'posted')
            ->tap(static fn ($inner) => CompanyQueryScope::applyColumn(
                $inner,
                'journal_entries.company_id',
                $companyId,
            ))
            ->tap(static fn ($inner) => BookQueryScope::apply(
                $inner,
                'journal_entries.book_code',
                $companyId,
                $bookCode,
            ));
    }

    /**
     * @return list<string>
     */
    private function keysetColumns(): array
    {
        return [
            'journal_entry_lines.id as line_id',
            'journal_entry_lines.journal_entry_id as entry_id',
            'journal_entry_lines.account_id',
            'journal_entry_lines.branch_id',
            'journal_entry_lines.debit',
            'journal_entry_lines.credit',
            'journal_entries.entry_number',
            'journal_entries.entry_date',
            'journal_entries.status',
            'journal_entries.book_code',
        ];
    }

    private function applyKeysetCursor(
        QueryBuilder $query,
        string $cursorDate,
        int $cursorEntryId,
        int $cursorLineId,
    ): void {
        $query->where(function (QueryBuilder $outer) use ($cursorDate, $cursorEntryId, $cursorLineId): void {
            $outer->where('journal_entries.entry_date', '>', $cursorDate)
                ->orWhere(function (QueryBuilder $sameDate) use ($cursorDate, $cursorEntryId): void {
                    $sameDate->where('journal_entries.entry_date', '=', $cursorDate)
                        ->where('journal_entries.id', '>', $cursorEntryId);
                })
                ->orWhere(function (QueryBuilder $sameEntry) use ($cursorDate, $cursorEntryId, $cursorLineId): void {
                    $sameEntry->where('journal_entries.entry_date', '=', $cursorDate)
                        ->where('journal_entries.id', '=', $cursorEntryId)
                        ->where('journal_entry_lines.id', '>', $cursorLineId);
                });
        });
    }

    /**
     * @return array{ok: bool, max_drift: string, checked_periods: int}
     */
    private function checkRollupParity(
        int $companyId,
        int $fiscalYearId,
        string $bookCode,
        GlPeriodicBalanceRollupService $rollupService,
    ): array {
        $periods = PeriodClosing::query()
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('book_code', $bookCode)
            ->where('status', 'closed')
            ->whereNotNull('period_month')
            ->tap(static fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->orderBy('period_year')
            ->orderBy('period_month')
            ->get(['period_year', 'period_month'])
            ->map(static fn (PeriodClosing $closing): array => [
                (int) $closing->period_year,
                (int) $closing->period_month,
            ])
            ->unique(static fn (array $period): string => $period[0] . '-' . $period[1])
            ->values();

        $maxDrift = '0.00';
        $checkedPeriods = 0;

        foreach ($periods as [$year, $month]) {
            $start = Carbon::create($year, $month, 1)->startOfDay();
            $end = $start->copy()->endOfMonth()->startOfDay();
            $startDate = $start->toDateString();
            $endDate = $end->toDateString();
            $periodChecked = false;

            foreach ([false, true] as $excludeClosingEntries) {
                $rollup = $rollupService->readClosedRangeTotals(
                    $companyId,
                    $fiscalYearId,
                    $startDate,
                    $endDate,
                    $bookCode,
                    $excludeClosingEntries,
                );

                if ($rollup === null) {
                    continue;
                }

                $periodChecked = true;
                $raw = $this->rawLedgerTotals(
                    $companyId,
                    $fiscalYearId,
                    $startDate,
                    $endDate,
                    $bookCode,
                    $excludeClosingEntries,
                );
                $drift = $this->compareTotals($rollup, $raw);

                if (bccomp($drift, $maxDrift, 2) > 0) {
                    $maxDrift = $drift;
                }
            }

            if ($periodChecked) {
                $checkedPeriods++;
            }
        }

        return [
            'ok' => $maxDrift === '0.00',
            'max_drift' => $maxDrift,
            'checked_periods' => $checkedPeriods,
        ];
    }

    /**
     * @return array<int, array{debit_total: string, credit_total: string}>
     */
    private function rawLedgerTotals(
        int $companyId,
        int $fiscalYearId,
        string $startDate,
        string $endDate,
        string $bookCode,
        bool $excludeClosingEntries,
    ): array {
        $query = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entries.fiscal_year_id', $fiscalYearId)
            ->where('journal_entries.status', 'posted')
            ->where('journal_entries.entry_date', '>=', $startDate)
            ->where('journal_entries.entry_date', '<=', $endDate)
            ->tap(static fn ($inner) => CompanyQueryScope::applyColumn(
                $inner,
                'journal_entries.company_id',
                $companyId,
            ))
            ->tap(static fn ($inner) => BookQueryScope::apply(
                $inner,
                'journal_entries.book_code',
                $companyId,
                $bookCode,
            ))
            ->groupBy('journal_entry_lines.account_id')
            ->select('journal_entry_lines.account_id')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) AS debit_total')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.credit), 0) AS credit_total');

        if ($excludeClosingEntries) {
            $closingCase = "CASE WHEN journal_entries.journal_type = 'closing'"
                . " OR journal_entries.entry_number LIKE 'CL-%'"
                . " OR journal_entries.entry_number LIKE '%-CL-%'"
                . ' THEN 1 ELSE 0 END';

            $query->whereRaw("{$closingCase} = 0");
        }

        $totals = [];

        foreach ($query->get() as $row) {
            $debit = self::normalizeDecimal($row->debit_total);
            $credit = self::normalizeDecimal($row->credit_total);

            if (bccomp($debit, '0.00', 2) === 0 && bccomp($credit, '0.00', 2) === 0) {
                continue;
            }

            $totals[(int) $row->account_id] = [
                'debit_total' => $debit,
                'credit_total' => $credit,
            ];
        }

        return $totals;
    }

    /**
     * @param  array<int, array{debit_total: string, credit_total: string}>  $rollup
     * @param  array<int, array{debit_total: string, credit_total: string}>  $raw
     */
    private function compareTotals(array $rollup, array $raw): string
    {
        $accountIds = array_values(array_unique([...array_keys($rollup), ...array_keys($raw)]));
        $maxDrift = '0.00';

        foreach ($accountIds as $accountId) {
            $rollupDebit = self::normalizeDecimal($rollup[$accountId]['debit_total'] ?? '0.00');
            $rollupCredit = self::normalizeDecimal($rollup[$accountId]['credit_total'] ?? '0.00');
            $rawDebit = self::normalizeDecimal($raw[$accountId]['debit_total'] ?? '0.00');
            $rawCredit = self::normalizeDecimal($raw[$accountId]['credit_total'] ?? '0.00');

            foreach ([[$rollupDebit, $rawDebit], [$rollupCredit, $rawCredit]] as [$left, $right]) {
                $diff = bcsub($left, $right, 2);

                if (str_starts_with($diff, '-')) {
                    $diff = substr($diff, 1);
                }

                if (bccomp($diff, $maxDrift, 2) > 0) {
                    $maxDrift = $diff;
                }
            }
        }

        return $maxDrift;
    }

    /**
     * @return array{
     *     ok: bool,
     *     peak_delta_mb: float,
     *     peak_delta_bytes: int,
     *     streamed_rows: int,
     *     batches: int
     * }
     */
    private function streamKeysetPages(
        int $companyId,
        int $fiscalYearId,
        string $bookCode,
        int $batchSize,
        int $maxBatches,
        float $memoryCapMb,
    ): array {
        $baseline = memory_get_usage(true);
        $peak = $baseline;
        $streamedRows = 0;
        $batches = 0;
        $cursor = null;

        for ($batch = 0; $batch < $maxBatches; $batch++) {
            $query = $this->baseKeysetQuery($companyId, $fiscalYearId, $bookCode);

            if ($cursor !== null) {
                $this->applyKeysetCursor($query, $cursor['date'], $cursor['entry_id'], $cursor['line_id']);
            }

            $rows = $query
                ->orderBy('journal_entries.entry_date')
                ->orderBy('journal_entries.id')
                ->orderBy('journal_entry_lines.id')
                ->limit($batchSize + 1)
                ->get($this->keysetColumns());

            $current = memory_get_usage(true);

            if ($current > $peak) {
                $peak = $current;
            }

            $hasMore = $rows->count() > $batchSize;

            if ($hasMore) {
                $rows = $rows->slice(0, $batchSize)->values();
            }

            $current = memory_get_usage(true);

            if ($current > $peak) {
                $peak = $current;
            }

            $pageCount = $rows->count();
            $streamedRows += $pageCount;
            $batches++;

            $lastRow = $rows->last();
            $nextCursor = $lastRow !== null
                ? [
                    'date' => (string) $lastRow->entry_date,
                    'entry_id' => (int) $lastRow->entry_id,
                    'line_id' => (int) $lastRow->line_id,
                ]
                : null;

            unset($rows, $lastRow);
            gc_collect_cycles();

            if (! $hasMore || $pageCount === 0 || $nextCursor === null) {
                break;
            }

            $cursor = $nextCursor;
        }

        $peakDeltaBytes = max(0, $peak - $baseline);
        $peakDeltaMb = round($peakDeltaBytes / 1048576, 4);
        $capBytes = (int) round($memoryCapMb * 1048576);
        $memoryOk = $memoryCapMb > 0 && $peakDeltaBytes <= $capBytes;

        return [
            'ok' => $memoryOk,
            'peak_delta_mb' => $peakDeltaMb,
            'peak_delta_bytes' => $peakDeltaBytes,
            'streamed_rows' => $streamedRows,
            'batches' => $batches,
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function renderSummary(array $summary): void
    {
        $explain = is_array($summary['explain'] ?? null) ? $summary['explain'] : [];
        $tbExplain = is_array($explain['tb_aggregation'] ?? null) ? $explain['tb_aggregation'] : [];
        $cursorExplain = is_array($explain['keyset_cursor'] ?? null) ? $explain['keyset_cursor'] : [];

        $this->table(
            ['Check', 'Status', 'Detail'],
            [
                [
                    'Covering indexes & EXPLAIN',
                    $summary['indexes_ok'] ? 'OK' : 'FAIL',
                    sprintf(
                        'tb_key=%s, cursor_key=%s',
                        (string) ($tbExplain['key'] ?? 'null'),
                        (string) ($cursorExplain['key'] ?? 'null'),
                    ),
                ],
                [
                    'Rollup parity',
                    $summary['parity_ok'] ? 'OK' : 'FAIL',
                    sprintf(
                        'max_drift=%s, checked_periods=%d',
                        (string) $summary['max_drift'],
                        (int) $summary['checked_periods'],
                    ),
                ],
                [
                    'Keyset streaming memory',
                    $summary['memory_ok'] ? 'OK' : 'FAIL',
                    sprintf(
                        'peak_delta_mb=%s, cap_mb=%s, streamed_rows=%d',
                        (string) $summary['peak_delta_mb'],
                        (string) $summary['memory_cap_mb'],
                        (int) $summary['streamed_rows'],
                    ),
                ],
            ],
        );

        $this->line('Status: ' . strtoupper((string) $summary['status']));
    }
}
