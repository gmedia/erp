<?php

namespace App\Actions\Pivot;

use App\Exceptions\ApiErrorException;
use App\Support\Accounting\BcMath;
use App\Support\Pivot\PivotDatasetRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Membangun tabel pivot ad-hoc dari dataset whitelist (T6A-PR8, #1420).
 *
 * Kontrak keamanan:
 * - Dataset, dimensi, metrik, dan filter hanya dikenali lewat kunci di {@see PivotDatasetRegistry}.
 *   Kunci tak dikenal menghasilkan 422 seragam (tanpa membocorkan skema).
 * - Identifier SQL berasal dari registri, bukan input. Nilai (tanggal, filter) selalu di-binding.
 * - Batas perusahaan/cabang dipaksakan oleh registri; caller wajib meneruskan konteks yang sudah di-resolve.
 * - Agregasi desimal dijumlah lewat BCMath (string), tanpa aritmetika float.
 *
 * Batas: 3 dimensi baris, 2 dimensi kolom, 1-5 metrik, 5 filter, rentang tanggal maksimal 366 hari,
 * sel hasil maksimal 5000.
 *
 * @phpstan-import-type Definition from PivotDatasetRegistry
 */
class BuildPivotReportAction
{
    /**
     * @param  array{dataset: string, rows?: list<string>, columns?: list<string>, metrics?: list<string>, filters?: list<array{dimension: string, value: string|int}>, date_from: string, date_to: string}  $config
     * @param  int|null  $companyId  perusahaan aktif request
     * @param  list<int>|null  $branchIds  cabang yang boleh diakses (null = tanpa batas cabang)
     * @return array{dataset: string, rows: list<array{key: string, label: string}>, columns: list<array{key: string, label: string}>, cells: list<array{row_key: string, col_key: string, metrics: array<string, string>}>, totals: array<string, string>}
     *
     * @throws ApiErrorException 422 untuk input tak valid atau hasil yang melebihi batas
     */
    public function execute(array $config, ?int $companyId, ?array $branchIds): array
    {
        $dataset = $config['dataset'];
        if (! PivotDatasetRegistry::has($dataset)) {
            throw PivotDatasetRegistry::invalid();
        }

        $definition = PivotDatasetRegistry::definition($dataset);

        $rowKeys = $config['rows'] ?? [];
        $columnKeys = $config['columns'] ?? [];
        $metricKeys = $config['metrics'] ?? [];
        $filters = $config['filters'] ?? [];

        $this->assertShape($rowKeys, $columnKeys, $metricKeys, $filters);
        $this->assertKeysIn($definition['dimensions'], [...$rowKeys, ...$columnKeys]);
        $this->assertKeysIn($definition['metrics'], $metricKeys);

        $filterKeys = array_map(fn (array $filter): string => $this->filterDimension($filter), $filters);
        $this->assertKeysIn($definition['dimensions'], $filterKeys);

        [$from, $to] = $this->assertDateRange($config);

        // Join hanya untuk dimensi/metrik/filter yang dipakai (alias tetap dari registri).
        $usedJoins = $this->joinsFor($definition, [...$rowKeys, ...$columnKeys, ...$filterKeys], $metricKeys);

        $query = PivotDatasetRegistry::baseQuery($dataset, $usedJoins, $companyId, $branchIds);
        $query->whereBetween($definition['dateColumn'], [$from->toDateString(), $to->toDateString()]);

        foreach ($filters as $filter) {
            $key = $this->filterDimension($filter);
            $query->where($definition['dimensions'][$key]['expression'], '=', $filter['value']);
        }

        $dimensionKeys = [...$rowKeys, ...$columnKeys];
        $query->selectRaw($this->selectClause($definition, $dimensionKeys, $metricKeys));

        if ($dimensionKeys !== []) {
            // groupByRaw: ekspresi (mis. DATE_FORMAT(...)) berasal dari registri dan tidak boleh di-backtick.
            $query->groupByRaw(implode(', ', array_map(
                static fn (string $key): string => $definition['dimensions'][$key]['expression'],
                $dimensionKeys,
            )));
        }

        // Baris hasil grup = jumlah sel (baris x kolom) yang muncul. Melebihi batas = 422, bukan terpotong diam-diam.
        $records = $query->get();

        if ($records->count() > PivotDatasetRegistry::MAX_RESULT_CELLS) {
            throw ApiErrorException::translated(422, 'pivot_report.too_many_cells', 'pivot_bi.too_many_cells');
        }

        return $this->shape($dataset, $definition, $rowKeys, $columnKeys, $metricKeys, $records);
    }

    /**
     * @param  Definition  $definition
     * @param  list<string>  $dimensionKeys
     * @param  list<string>  $metricKeys
     * @return list<string>
     */
    private function joinsFor(array $definition, array $dimensionKeys, array $metricKeys): array
    {
        $joins = [];
        foreach ($dimensionKeys as $key) {
            if ($definition['dimensions'][$key]['join'] !== null) {
                $joins[] = $definition['dimensions'][$key]['join'];
            }
        }
        foreach ($metricKeys as $key) {
            if ($definition['metrics'][$key]['join'] !== null) {
                $joins[] = $definition['metrics'][$key]['join'];
            }
        }

        return array_values(array_unique($joins));
    }

    /**
     * @param  list<string>  $rowKeys
     * @param  list<string>  $columnKeys
     * @param  list<string>  $metricKeys
     * @param  list<mixed>  $filters
     */
    private function assertShape(array $rowKeys, array $columnKeys, array $metricKeys, array $filters): void
    {
        $dimensionKeys = [...$rowKeys, ...$columnKeys];

        if (count($rowKeys) > PivotDatasetRegistry::MAX_ROW_DIMENSIONS
            || count($columnKeys) > PivotDatasetRegistry::MAX_COLUMN_DIMENSIONS
            || count($metricKeys) < 1
            || count($metricKeys) > PivotDatasetRegistry::MAX_METRICS
            || count($filters) > PivotDatasetRegistry::MAX_FILTERS
            || count($dimensionKeys) !== count(array_unique($dimensionKeys))
            || count($metricKeys) !== count(array_unique($metricKeys))
        ) {
            throw PivotDatasetRegistry::invalid();
        }
    }

    /**
     * @param  array<string, mixed>  $allowed
     * @param  list<string>  $keys
     */
    private function assertKeysIn(array $allowed, array $keys): void
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $allowed)) {
                throw PivotDatasetRegistry::invalid();
            }
        }
    }

    /**
     * @param  array<mixed>  $filter
     */
    private function filterDimension(array $filter): string
    {
        $dimension = $filter['dimension'] ?? null;

        if (! is_string($dimension)) {
            throw PivotDatasetRegistry::invalid();
        }

        return $dimension;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function assertDateRange(array $config): array
    {
        $from = $this->parseDate($config['date_from'] ?? null);
        $to = $this->parseDate($config['date_to'] ?? null);

        if ($from->gt($to) || $from->diffInDays($to) > PivotDatasetRegistry::MAX_DATE_RANGE_DAYS) {
            throw ApiErrorException::translated(422, 'pivot_report.date_range_exceeded', 'pivot_bi.date_range_exceeded');
        }

        return [$from, $to];
    }

    private function parseDate(mixed $value): CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw PivotDatasetRegistry::invalid();
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value)
            ?: throw PivotDatasetRegistry::invalid();
    }

    /**
     * Klausa SELECT: dimensi sebagai d_{i}, metrik sebagai m_{i}. Semua ekspresi berasal dari registri.
     *
     * @param  Definition  $definition
     * @param  list<string>  $dimensionKeys
     * @param  list<string>  $metricKeys
     */
    private function selectClause(array $definition, array $dimensionKeys, array $metricKeys): string
    {
        $parts = [];

        foreach ($dimensionKeys as $index => $key) {
            $parts[] = $definition['dimensions'][$key]['expression'] . " as d_{$index}";
        }

        foreach ($metricKeys as $index => $key) {
            $metric = $definition['metrics'][$key];
            $aggregate = $metric['function'] === 'count'
                ? 'COUNT(' . ($metric['expression'] ?? '*') . ')'
                : 'SUM(' . $metric['expression'] . ')';
            $parts[] = $aggregate . " as m_{$index}";
        }

        return implode(', ', $parts);
    }

    /**
     * Susun tabel pivot. Sum dijumlah dengan BCMath pada 4 dp lalu dibulatkan ke 2 dp; count berupa bilangan bulat.
     *
     * @param  Definition  $definition
     * @param  list<string>  $rowKeys
     * @param  list<string>  $columnKeys
     * @param  list<string>  $metricKeys
     * @param  Collection<int, stdClass>  $records
     * @return array{dataset: string, rows: list<array{key: string, label: string}>, columns: list<array{key: string, label: string}>, cells: list<array{row_key: string, col_key: string, metrics: array<string, string>}>, totals: array<string, string>}
     */
    private function shape(string $dataset, array $definition, array $rowKeys, array $columnKeys, array $metricKeys, Collection $records): array
    {
        $rowIndexes = array_keys($rowKeys);
        $colIndexes = array_map(static fn (int $i): int => $i + count($rowKeys), array_keys($columnKeys));

        $rowSet = [];
        $colSet = [];
        $cells = [];
        $totals = array_fill_keys($metricKeys, '0.0000');

        foreach ($records as $record) {
            $rowValue = $this->joinValues($record, $rowIndexes);
            $colValue = $this->joinValues($record, $colIndexes);

            $rowSet[$rowValue] = true;
            $colSet[$colValue] = true;

            $metrics = [];
            foreach ($metricKeys as $index => $key) {
                $raw = (string) ($record->{"m_{$index}"} ?? '0');

                if ($definition['metrics'][$key]['function'] === 'count') {
                    $metrics[$key] = (string) (int) $raw;
                    $totals[$key] = bcadd($totals[$key], (string) (int) $raw, 4);

                    continue;
                }

                $metrics[$key] = BcMath::round(bcadd($raw, '0', 4), 2);
                $totals[$key] = bcadd($totals[$key], $raw, 4);
            }

            $cells[] = ['row_key' => $rowValue, 'col_key' => $colValue, 'metrics' => $metrics];
        }

        foreach ($metricKeys as $key) {
            $totals[$key] = $definition['metrics'][$key]['function'] === 'count'
                ? (string) (int) $totals[$key]
                : BcMath::round($totals[$key], 2);
        }

        $rowList = array_keys($rowSet);
        $colList = array_keys($colSet);
        sort($rowList, SORT_STRING);
        sort($colList, SORT_STRING);

        usort($cells, static fn (array $a, array $b): int => [$a['row_key'], $a['col_key']] <=> [$b['row_key'], $b['col_key']]);

        return [
            'dataset' => $dataset,
            'rows' => array_map(static fn (string $v): array => ['key' => $v, 'label' => $v], $rowList),
            'columns' => array_map(static fn (string $v): array => ['key' => $v, 'label' => $v], $colList),
            'cells' => $cells,
            'totals' => $totals,
        ];
    }

    /**
     * Gabungkan nilai dimensi menjadi satu kunci. Tanpa dimensi = '*' (satu sel agregat).
     *
     * @param  list<int>  $indexes
     */
    private function joinValues(object $record, array $indexes): string
    {
        if ($indexes === []) {
            return '*';
        }

        $parts = [];
        foreach ($indexes as $index) {
            $parts[] = (string) ($record->{"d_{$index}"} ?? '');
        }

        return implode(' | ', $parts);
    }
}
