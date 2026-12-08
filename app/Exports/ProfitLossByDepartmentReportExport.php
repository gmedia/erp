<?php

namespace App\Exports;

use App\Exports\Concerns\AbstractFinancialReportExport;
use App\Services\FinancialReportService;
use Illuminate\Support\Collection;

/**
 * Ekspor pivot Laba Rugi per departemen. Kolom: Section, Code, Name, satu kolom per
 * departemen (+ Tanpa Departemen), lalu Total. Laporan dihitung sekali (lazy) agar header
 * kolom departemen dan isi baris berasal dari data yang sama.
 */
class ProfitLossByDepartmentReportExport extends AbstractFinancialReportExport
{
    private const IDENTITY_COLUMNS = 3;

    /** @var array<string, mixed>|null */
    private ?array $report = null;

    public function headings(): array
    {
        $headings = ['Section', 'Code', 'Name'];

        foreach ($this->report()['departments'] as $department) {
            $headings[] = $department['name'] ?? 'Without Department';
        }

        $headings[] = 'Total';

        return $headings;
    }

    /**
     * Semua kolom angka (departemen + total) memakai format mata uang. Dipetakan lewat posisi,
     * bukan nama header, karena nama departemen bebas.
     *
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        $formats = [];
        $columnCount = count($this->headings());

        for ($index = self::IDENTITY_COLUMNS + 1; $index <= $columnCount; $index++) {
            $formats[$this->columnLetterFor($index)] = $this->excelCurrencyFormat();
        }

        return $formats;
    }

    public function collection(): Collection
    {
        $report = $this->report();
        $departmentKeys = array_column($report['departments'], 'key');

        $rows = [
            ...$this->accountRows($report['revenues'], 'Revenues', $departmentKeys),
            ...$this->accountRows($report['expenses'], 'Expenses', $departmentKeys),
            $this->totalRow('Revenues', 'Total Revenues', $report['totals']['revenue'], $departmentKeys),
            $this->totalRow('Expenses', 'Total Expenses', $report['totals']['expense'], $departmentKeys),
            $this->totalRow('Net Income', 'Net Income', $report['totals']['net_income'], $departmentKeys),
        ];

        return collect($rows);
    }

    /**
     * @return array<string, mixed>
     */
    private function report(): array
    {
        return $this->report ??= app(FinancialReportService::class)->getProfitLossByDepartment(
            $this->resolveFiscalYearId(),
            $this->resolveBranchId(),
            $this->resolveCompanyId(),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $accounts
     * @param  list<string>  $departmentKeys
     * @return list<array<int, mixed>>
     */
    private function accountRows(array $accounts, string $section, array $departmentKeys): array
    {
        $rows = [];

        foreach ($accounts as $account) {
            $row = [$section, $account['code'], str_repeat('    ', max(0, ($account['level'] ?? 1) - 1)) . $account['name']];

            foreach ($departmentKeys as $key) {
                $row[] = $this->numericValue($account['by_department'][$key] ?? 0);
            }

            $row[] = $this->numericValue($account['total']);
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param  array{by_department: array<string, float>, total: float}  $total
     * @param  list<string>  $departmentKeys
     * @return array<int, mixed>
     */
    private function totalRow(string $section, string $label, array $total, array $departmentKeys): array
    {
        $row = [$section, '', $label];

        foreach ($departmentKeys as $key) {
            $row[] = $this->numericValue($total['by_department'][$key] ?? 0);
        }

        $row[] = $this->numericValue($total['total']);

        return $row;
    }

    private function columnLetterFor(int $position): string
    {
        $letter = '';

        while ($position > 0) {
            $remainder = ($position - 1) % 26;
            $letter = chr(65 + $remainder) . $letter;
            $position = intdiv($position - 1, 26);
        }

        return $letter;
    }
}
