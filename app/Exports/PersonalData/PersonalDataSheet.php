<?php

declare(strict_types=1);

namespace App\Exports\PersonalData;

use App\Exports\Concerns\WritesTextCells;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

final class PersonalDataSheet extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithTitle
{
    use WritesTextCells;

    private const MAX_TITLE_LENGTH = 31;

    /**
     * @param  list<string>  $headings
     * @param  list<list<string|null>>  $rows
     */
    public function __construct(
        private readonly string $name,
        private readonly array $headings,
        private readonly array $rows,
    ) {}

    public function title(): string
    {
        return mb_substr(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $this->name), 0, self::MAX_TITLE_LENGTH);
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return $this->headings;
    }

    /**
     * @return list<list<string|null>>
     */
    public function array(): array
    {
        return $this->rows;
    }

    /**
     * Menimpa binder trait agar semua sel tetap teks: NIK, NPWP, dan string desimal tidak boleh berubah menjadi angka
     * (binder trait mengubah string desimal menjadi float), nol di depan tidak hilang, dan `=` tidak menjadi formula.
     */
    public function bindValue(Cell $cell, mixed $value): bool
    {
        if ($value === null) {
            return parent::bindValue($cell, $value);
        }

        $cell->setValueExplicit(DataType::checkString((string) $value), DataType::TYPE_STRING);

        return true;
    }
}
