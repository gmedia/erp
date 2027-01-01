<?php

namespace App\Services\Analytics;

use App\Exceptions\ApiErrorException;
use App\Support\Company\CompanyQueryScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Mesin Pivot BI deterministik dan read-only (#2308).
 *
 * Kontrak keamanan:
 * - Dataset, dimensi baris/kolom, dan metrik hanya dikenali lewat allowlist tetap di kelas ini;
 *   tidak ada identifier SQL yang berasal dari input pengguna.
 * - Query dibatasi perusahaan aktif (CompanyQueryScope) dan cabang yang diizinkan (ResolvesBranchScope),
 *   memakai kolom tanggal/status terindeks, serta hanya status posted/terkonfirmasi sesuai laporan.
 * - Agregasi uang memakai BCMath (string), tanpa cast float.
 * - Kardinalitas dibatasi deterministik: maksimal 50 baris x 12 kolom; sisanya dilebur ke bucket `other`.
 *
 * @phpstan-type Definition array{
 *     base: string,
 *     joins: array<string, string>,
 *     company_column: string,
 *     branch_column: string,
 *     date_column: string,
 *     amount_column: string,
 *     status_mode: string,
 *     status_column: string,
 *     status_values: list<string>,
 *     dimensions: array<string, string>,
 * }
 */
final class PivotAnalyticsService
{
    public const DATASET_SALES_INVOICES = 'sales_invoices';

    public const DATASET_PURCHASE_BILLS = 'purchase_bills';

    public const DATASET_JOURNAL_LINES = 'journal_lines';

    /** @var list<string> */
    public const DATASETS = [
        self::DATASET_SALES_INVOICES,
        self::DATASET_PURCHASE_BILLS,
        self::DATASET_JOURNAL_LINES,
    ];

    /** @var list<string> */
    public const METRICS = ['sum', 'count'];

    public const MAX_DATE_RANGE_DAYS = 366;

    public const MAX_ROWS = 50;

    public const MAX_COLUMNS = 12;

    public const OTHER_KEY = 'other';

    public const OTHER_LABEL = 'Other';

    /**
     * @return list<string>
     */
    public static function datasetKeys(): array
    {
        return self::DATASETS;
    }

    public static function hasDataset(string $dataset): bool
    {
        return in_array($dataset, self::DATASETS, true);
    }

    /**
     * @return list<string>
     */
    public static function metricKeys(): array
    {
        return self::METRICS;
    }

    /**
     * Dimensi yang diizinkan per dataset.
     *
     * @return list<string>
     */
    public static function dimensionsFor(string $dataset): array
    {
        $definition = self::definitionOrNull($dataset);

        return $definition === null ? [] : array_keys($definition['dimensions']);
    }

    /**
     * Definisi dataset allowlist. Semua ekspresi SQL berasal dari definisi tetap ini.
     *
     * @return Definition
     */
    private static function definition(string $dataset): array
    {
        return match ($dataset) {
            self::DATASET_SALES_INVOICES => [
                'base' => 'customer_invoices as ci',
                'joins' => [
                    'customers as cu' => 'cu.id = ci.customer_id',
                    'branches as br' => 'br.id = ci.branch_id',
                ],
                'company_column' => 'ci.company_id',
                'branch_column' => 'ci.branch_id',
                'date_column' => 'ci.invoice_date',
                'amount_column' => 'ci.grand_total',
                'status_mode' => 'exclude',
                'status_column' => 'ci.status',
                'status_values' => ['draft', 'cancelled', 'void'],
                'dimensions' => [
                    'month' => "DATE_FORMAT(ci.invoice_date, '%Y-%m')",
                    'branch' => "COALESCE(br.name, '(none)')",
                    'status' => "COALESCE(ci.status, '(none)')",
                    'customer' => "COALESCE(cu.name, '(none)')",
                ],
            ],
            self::DATASET_PURCHASE_BILLS => [
                'base' => 'supplier_bills as sb',
                'joins' => [
                    'suppliers as su' => 'su.id = sb.supplier_id',
                    'branches as br' => 'br.id = sb.branch_id',
                ],
                'company_column' => 'sb.company_id',
                'branch_column' => 'sb.branch_id',
                'date_column' => 'sb.bill_date',
                'amount_column' => 'sb.grand_total',
                'status_mode' => 'exclude',
                'status_column' => 'sb.status',
                'status_values' => ['draft', 'cancelled', 'void', 'pending_match_approval'],
                'dimensions' => [
                    'month' => "DATE_FORMAT(sb.bill_date, '%Y-%m')",
                    'branch' => "COALESCE(br.name, '(none)')",
                    'status' => "COALESCE(sb.status, '(none)')",
                    'supplier' => "COALESCE(su.name, '(none)')",
                ],
            ],
            self::DATASET_JOURNAL_LINES => [
                'base' => 'journal_entry_lines as jl',
                'joins' => [
                    'journal_entries as je' => 'je.id = jl.journal_entry_id',
                    'accounts as ac' => 'ac.id = jl.account_id',
                    'branches as br' => 'br.id = COALESCE(jl.branch_id, je.branch_id)',
                ],
                'company_column' => 'je.company_id',
                'branch_column' => 'COALESCE(jl.branch_id, je.branch_id)',
                'date_column' => 'je.entry_date',
                'amount_column' => 'jl.debit',
                'status_mode' => 'include',
                'status_column' => 'je.status',
                'status_values' => ['posted'],
                'dimensions' => [
                    'month' => "DATE_FORMAT(je.entry_date, '%Y-%m')",
                    'branch' => "COALESCE(br.name, '(none)')",
                    'status' => "COALESCE(je.status, '(none)')",
                    'account_type' => "COALESCE(ac.type, '(none)')",
                ],
            ],
            default => throw self::invalidQuery(),
        };
    }

    /**
     * @return Definition|null
     */
    private static function definitionOrNull(string $dataset): ?array
    {
        if (! in_array($dataset, self::DATASETS, true)) {
            return null;
        }

        return self::definition($dataset);
    }

    /**
     * Ambil maksimal `$max` kunci teratas; sisanya dilebur ke bucket `other`.
     *
     * @param  list<string>  $sortedKeys
     * @return array{0: list<string>, 1: array<string, string>}
     */
    private static function bucketKeys(array $sortedKeys, int $max): array
    {
        if (count($sortedKeys) <= $max) {
            $map = [];

            foreach ($sortedKeys as $key) {
                $map[$key] = $key;
            }

            return [$sortedKeys, $map];
        }

        $kept = array_slice($sortedKeys, 0, $max - 1);
        $map = [];

        foreach ($kept as $key) {
            $map[$key] = $key;
        }

        foreach (array_slice($sortedKeys, $max - 1) as $key) {
            $map[$key] = self::OTHER_KEY;
        }

        $order = $kept;

        if (! in_array(self::OTHER_KEY, $order, true)) {
            $order[] = self::OTHER_KEY;
        }

        return [$order, $map];
    }

    private static function normalizeKey(string $value): string
    {
        return $value === '' ? '(none)' : $value;
    }

    private static function invalidQuery(): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'pivot_analytics.invalid_query',
            'pivot_analytics.invalid_query',
        );
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{
     *     dataset: string,
     *     row_dim: string,
     *     col_dim: string,
     *     metric: string,
     *     date_from: string,
     *     date_to: string,
     *     rows: list<array{key: string, label: string}>,
     *     columns: list<array{key: string, label: string}>,
     *     matrix: array<string, array<string, string>>,
     *     row_totals: array<string, string>,
     *     col_totals: array<string, string>,
     *     grand_total: string,
     *     truncated: bool,
     * }
     *
     * @throws ApiErrorException 422 untuk input di luar allowlist atau rentang tanggal tidak valid
     */
    public function execute(array $params, int $companyId, ?int $branchId): array
    {
        $dataset = $params['dataset'] ?? null;
        $rowDim = $params['row_dim'] ?? null;
        $colDim = $params['col_dim'] ?? null;
        $metric = $params['metric'] ?? null;
        $dateFrom = $params['date_from'] ?? null;
        $dateTo = $params['date_to'] ?? null;

        if (! is_string($dataset) || ! is_string($rowDim) || ! is_string($colDim)
            || ! is_string($metric) || ! is_string($dateFrom) || ! is_string($dateTo)
        ) {
            throw self::invalidQuery();
        }

        $definition = self::definitionOrNull($dataset);

        if ($definition === null
            || ! array_key_exists($rowDim, $definition['dimensions'])
            || ! array_key_exists($colDim, $definition['dimensions'])
            || ! in_array($metric, self::METRICS, true)
        ) {
            throw self::invalidQuery();
        }

        [$from, $to] = $this->assertDateRange($dateFrom, $dateTo);

        $records = $this->query($definition, $rowDim, $colDim, $metric, $from, $to, $companyId, $branchId);

        $scale = $metric === 'sum' ? 2 : 0;
        $zero = $scale === 0 ? '0' : '0.00';

        $cells = [];

        foreach ($records as $record) {
            $rowKey = self::normalizeKey((string) ($record->row_key ?? ''));
            $colKey = self::normalizeKey((string) ($record->col_key ?? ''));
            $value = bcadd('0', (string) ($record->aggregate_value ?? '0'), $scale);

            $cells[$rowKey][$colKey] = bcadd($cells[$rowKey][$colKey] ?? $zero, $value, $scale);
        }

        [$rowOrder, $colOrder, $matrix, $rowTotals, $colTotals, $grandTotal, $truncated] = $this->shape(
            $cells,
            $scale,
            $zero,
        );

        $labelFor = static fn (string $key): string => $key === self::OTHER_KEY ? self::OTHER_LABEL : $key;

        return [
            'dataset' => $dataset,
            'row_dim' => $rowDim,
            'col_dim' => $colDim,
            'metric' => $metric,
            'date_from' => $from->toDateString(),
            'date_to' => $to->toDateString(),
            'rows' => array_map(static fn (string $key): array => ['key' => $key, 'label' => $labelFor($key)], $rowOrder),
            'columns' => array_map(static fn (string $key): array => ['key' => $key, 'label' => $labelFor($key)], $colOrder),
            'matrix' => $matrix,
            'row_totals' => $rowTotals,
            'col_totals' => $colTotals,
            'grand_total' => $grandTotal,
            'truncated' => $truncated,
        ];
    }

    /**
     * @param  Definition  $definition
     * @return Collection<int, stdClass>
     */
    private function query(
        array $definition,
        string $rowDim,
        string $colDim,
        string $metric,
        CarbonImmutable $from,
        CarbonImmutable $to,
        int $companyId,
        ?int $branchId,
    ): Collection {
        $query = DB::table($definition['base']);

        foreach ($definition['joins'] as $table => $on) {
            $query->leftJoin($table, static function (JoinClause $join) use ($on): void {
                $join->whereRaw($on);
            });
        }

        $this->applyScope($query, $definition, $companyId, $branchId);

        if ($definition['status_mode'] === 'include') {
            $query->whereIn($definition['status_column'], $definition['status_values']);
        } else {
            $query->whereNotIn($definition['status_column'], $definition['status_values']);
        }

        $query->whereBetween($definition['date_column'], [$from->toDateString(), $to->toDateString()]);

        $rowExpression = $definition['dimensions'][$rowDim];
        $colExpression = $definition['dimensions'][$colDim];
        $metricExpression = $metric === 'sum'
            ? 'SUM(' . $definition['amount_column'] . ')'
            : 'COUNT(*)';

        $query->selectRaw("{$rowExpression} as row_key, {$colExpression} as col_key, {$metricExpression} as aggregate_value")
            ->groupByRaw($rowExpression)
            ->groupByRaw($colExpression);

        return $query->get();
    }

    /**
     * @param  Definition  $definition
     */
    private function applyScope(Builder $query, array $definition, int $companyId, ?int $branchId): void
    {
        CompanyQueryScope::applyColumn($query, $definition['company_column'], $companyId);

        if ($branchId !== null) {
            $query->whereRaw($definition['branch_column'] . ' = ?', [$branchId]);
        }
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function assertDateRange(string $dateFrom, string $dateTo): array
    {
        $from = $this->parseDate($dateFrom);
        $to = $this->parseDate($dateTo);

        if ($from->gt($to) || $from->diffInDays($to) > self::MAX_DATE_RANGE_DAYS) {
            throw ApiErrorException::translated(
                422,
                'pivot_analytics.date_range_exceeded',
                'pivot_analytics.date_range_exceeded',
            );
        }

        return [$from, $to];
    }

    private function parseDate(string $value): CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw self::invalidQuery();
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        if ($parsed === null) {
            throw self::invalidQuery();
        }

        return $parsed;
    }

    /**
     * Bentuk matriks final, total, dan batas kardinalitas deterministik.
     *
     * @param  array<string, array<string, string>>  $cells
     * @return array{
     *     0: list<string>,
     *     1: list<string>,
     *     2: array<string, array<string, string>>,
     *     3: array<string, string>,
     *     4: array<string, string>,
     *     5: string,
     *     6: bool,
     * }
     */
    private function shape(array $cells, int $scale, string $zero): array
    {
        $rowTotals = [];
        $colTotals = [];
        $grandTotal = $zero;

        foreach ($cells as $rowKey => $columns) {
            foreach ($columns as $colKey => $value) {
                $rowTotals[$rowKey] = bcadd($rowTotals[$rowKey] ?? $zero, $value, $scale);
                $colTotals[$colKey] = bcadd($colTotals[$colKey] ?? $zero, $value, $scale);
                $grandTotal = bcadd($grandTotal, $value, $scale);
            }
        }

        $rowKeys = array_keys($cells);
        $colKeys = array_keys($colTotals);

        usort($rowKeys, static function (string $a, string $b) use ($rowTotals, $scale): int {
            $comparison = bccomp($rowTotals[$b] ?? '0', $rowTotals[$a] ?? '0', $scale);

            return $comparison !== 0 ? $comparison : strcmp($a, $b);
        });

        usort($colKeys, static function (string $a, string $b) use ($colTotals, $scale): int {
            $comparison = bccomp($colTotals[$b] ?? '0', $colTotals[$a] ?? '0', $scale);

            return $comparison !== 0 ? $comparison : strcmp($a, $b);
        });

        $truncated = count($rowKeys) > self::MAX_ROWS || count($colKeys) > self::MAX_COLUMNS;

        [$rowOrder, $rowMap] = self::bucketKeys($rowKeys, self::MAX_ROWS);
        [$colOrder, $colMap] = self::bucketKeys($colKeys, self::MAX_COLUMNS);

        $finalCells = [];

        foreach ($cells as $rowKey => $columns) {
            $mappedRow = $rowMap[$rowKey] ?? self::OTHER_KEY;

            foreach ($columns as $colKey => $value) {
                $mappedCol = $colMap[$colKey] ?? self::OTHER_KEY;
                $finalCells[$mappedRow][$mappedCol] = bcadd(
                    $finalCells[$mappedRow][$mappedCol] ?? $zero,
                    $value,
                    $scale,
                );
            }
        }

        $matrix = [];
        $finalRowTotals = [];
        $finalColTotals = [];
        $finalGrandTotal = $zero;

        foreach ($rowOrder as $rowKey) {
            $matrix[$rowKey] = [];
            $rowSum = $zero;

            foreach ($colOrder as $colKey) {
                $value = $finalCells[$rowKey][$colKey] ?? $zero;
                $matrix[$rowKey][$colKey] = $value;
                $rowSum = bcadd($rowSum, $value, $scale);
                $finalColTotals[$colKey] = bcadd($finalColTotals[$colKey] ?? $zero, $value, $scale);
                $finalGrandTotal = bcadd($finalGrandTotal, $value, $scale);
            }

            $finalRowTotals[$rowKey] = $rowSum;
        }

        foreach ($colOrder as $colKey) {
            $finalColTotals[$colKey] ??= $zero;
        }

        return [
            $rowOrder,
            $colOrder,
            $matrix,
            $finalRowTotals,
            $finalColTotals,
            $finalGrandTotal,
            $truncated,
        ];
    }
}
