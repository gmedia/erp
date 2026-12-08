<?php

namespace App\Exports;

use App\Actions\Projects\IndexProjectProfitabilityReportAction;
use App\Exports\Concerns\ExportsNumberFormats;
use App\Exports\Concerns\WritesTextCells;
use Generator;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Ekspor laporan profitabilitas proyek (T4C-PR6, #1120). Memakai aksi indeks yang sama dengan halaman
 * sehingga angka identik; nilai uang diekspor sebagai angka agar dapat dihitung ulang di Excel.
 */
class ProjectProfitabilityExport implements FromGenerator, ShouldAutoSize, WithColumnFormatting, WithCustomValueBinder, WithHeadings, WithMapping, WithStyles
{
    use ExportsNumberFormats;
    use WritesTextCells;

    /**
     * @param  array<string, mixed>  $filters  search, status, customer_id, date_from, date_to
     * @param  array<int, int>  $branchIds  cabang yang diizinkan di perusahaan aktif
     */
    public function __construct(
        private readonly array $filters,
        private readonly array $branchIds,
        private readonly ?int $companyId = null,
    ) {}

    /**
     * @return Generator<int, array<string, mixed>>
     */
    public function generator(): Generator
    {
        return app(IndexProjectProfitabilityReportAction::class)->allMetrics(
            $this->filters,
            $this->branchIds,
            $this->dateOrNull('date_from'),
            $this->dateOrNull('date_to'),
            $this->companyId,
        );
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return [
            'Project Number',
            'Project Name',
            'Customer',
            'Status',
            'Contract Value',
            'Budget',
            'Actual Labor Cost',
            'Actual Direct Cost',
            'Total Actual Cost',
            'Budget Variance',
            'Budget Utilization %',
            'Recognized Revenue',
            'Billed Revenue',
            'Gross Margin',
            'Gross Margin %',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<int, mixed>
     */
    public function map($row): array
    {
        return [
            $row['project_number'],
            $row['name'],
            $row['customer']['name'] ?? '-',
            ucfirst(str_replace('_', ' ', (string) $row['status'])),
            $this->numericValue($row['contract_value']),
            $this->numericValue($row['budget_amount']),
            $this->numericValue($row['actual_labor_cost']),
            $this->numericValue($row['actual_expense_cost']),
            $this->numericValue($row['total_actual_cost']),
            $this->numericValue($row['budget_variance']),
            $this->numericValue($row['budget_utilization_percent']),
            $this->numericValue($row['recognized_revenue']),
            $this->numericValue($row['billed_revenue']),
            $this->numericValue($row['gross_margin']),
            $this->numericValue($row['gross_margin_percent']),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        return $this->buildColumnFormats($this->headings());
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function currencyColumnHeadings(): array
    {
        return [
            'Contract Value',
            'Budget',
            'Actual Labor Cost',
            'Actual Direct Cost',
            'Total Actual Cost',
            'Budget Variance',
            'Recognized Revenue',
            'Billed Revenue',
            'Gross Margin',
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function numericColumnHeadings(): array
    {
        return ['Budget Utilization %', 'Gross Margin %'];
    }

    private function dateOrNull(string $key): ?string
    {
        $value = $this->filters[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
