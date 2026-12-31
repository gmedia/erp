<?php

declare(strict_types=1);

namespace App\Exports\PersonalData;

use App\Exports\Concerns\WritesTextCells;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Berkas akses data pribadi (#2263): satu lembar per tabel sumber.
 */
final class PersonalDataExport implements WithCustomValueBinder, WithMultipleSheets
{
    use Exportable;
    use WritesTextCells;

    /**
     * @param  list<PersonalDataSheet>  $sheets
     */
    public function __construct(private readonly array $sheets) {}

    /**
     * @return list<PersonalDataSheet>
     */
    public function sheets(): array
    {
        return $this->sheets;
    }
}
