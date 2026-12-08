<?php

namespace App\Exports;

use App\Exports\Concerns\WritesTextCells;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;

/**
 * Ekspor satu laporan konsolidasi sebagai tabel datar (T4D-PR5, #1098).
 */
class ConsolidationStatementExport implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithHeadings
{
    use WritesTextCells;

    /**
     * @param  list<string>  $headings
     * @param  list<list<string>>  $rows
     */
    public function __construct(
        private readonly array $headings,
        private readonly array $rows,
    ) {}

    /**
     * @return list<list<string>>
     */
    public function array(): array
    {
        return $this->rows;
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return $this->headings;
    }
}
