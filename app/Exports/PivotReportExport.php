<?php

namespace App\Exports;

use App\Exports\Concerns\WritesTextCells;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;

/**
 * Ekspor Excel hasil pivot ad-hoc (T6A-PR9, #1421). Teks ditulis lewat TextSafeValueBinder.
 */
class PivotReportExport implements FromArray, WithCustomValueBinder
{
    use WritesTextCells;

    /**
     * @param  array{dataset: string, rows: list<array{key: string, label: string}>, columns: list<array{key: string, label: string}>, cells: list<array{row_key: string, col_key: string, metrics: array<string, string>}>, totals: array<string, string>}  $result
     * @param  list<string>  $metricKeys
     * @param  list<string>  $metricLabels
     */
    public function __construct(
        private readonly array $result,
        private readonly array $metricKeys,
        private readonly array $metricLabels,
        private readonly string $rowsHeading,
    ) {}

    /**
     * @return list<list<string|int|float|null>>
     */
    public function array(): array
    {
        $columns = $this->result['columns'];
        $hasColumns = $columns !== [];
        $columnTargets = $hasColumns ? array_column($columns, 'key') : ['*'];

        $grid = [];
        foreach ($this->result['cells'] as $cell) {
            $grid[$cell['row_key']][$cell['col_key']] = $cell['metrics'];
        }

        $header = [$this->rowsHeading];
        foreach ($hasColumns ? $columns : [['label' => null]] as $column) {
            foreach ($this->metricLabels as $label) {
                $header[] = $column['label'] === null ? $label : $column['label'] . ' - ' . $label;
            }
        }

        $rows = [$header];

        foreach ($this->result['rows'] as $row) {
            $line = [$row['label']];
            foreach ($columnTargets as $colKey) {
                foreach ($this->metricKeys as $metricKey) {
                    $value = $grid[$row['key']][$colKey][$metricKey] ?? null;
                    $line[] = $value === null ? null : $this->toNumber($value);
                }
            }
            $rows[] = $line;
        }

        if (! $hasColumns) {
            $total = ['Total'];
            foreach ($this->metricKeys as $metricKey) {
                $total[] = $this->toNumber($this->result['totals'][$metricKey] ?? '0');
            }
            $rows[] = $total;
        }

        return $rows;
    }

    private function toNumber(string $value): int|float|string
    {
        if (preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return is_numeric($value) ? (float) $value : $value;
    }
}
