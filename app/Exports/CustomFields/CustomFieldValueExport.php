<?php

namespace App\Exports\CustomFields;

use App\Exports\Concerns\WritesTextCells;
use App\Models\CustomFieldDefinition;
use App\Services\CustomFields\CustomFieldSpreadsheet;
use App\Services\CustomFields\CustomFieldValueService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;

/**
 * Ekspor nilai field kustom (T6A-PR7, #1419) dalam format LONG: satu baris = satu nilai
 * (`entity`, `entity_id`, `code`, `value`). Format ini identik dengan kontrak `CustomFieldValueImport`,
 * sehingga berkas ekspor bisa diimpor kembali tanpa transformasi.
 *
 * - Hanya record yang sudah lolos locator (perusahaan + cabang) yang ikut; sisanya tidak pernah masuk.
 * - Definisi aktif saja. Nilai kosong tidak diekspor (tidak ada baris), agar impor ulang tidak menghapus data.
 * - Dibatasi `MAX_EXPORT_ROWS` baris nilai.
 */
class CustomFieldValueExport implements FromCollection, WithCustomValueBinder, WithHeadings
{
    use WritesTextCells;

    /**
     * @param  string  $entity  whitelist (sudah divalidasi)
     * @param  list<Model>  $records  record yang sudah lolos locator
     * @param  Collection<int, CustomFieldDefinition>  $definitions  definisi aktif entity (urut sort_order)
     */
    public function __construct(
        private readonly string $entity,
        private readonly array $records,
        private readonly Collection $definitions,
        private readonly int $companyId,
        private readonly CustomFieldValueService $values,
    ) {}

    public function collection(): Collection
    {
        $rows = collect();

        foreach ($this->records as $record) {
            $entityId = (int) $record->getKey();
            $map = $this->values->getValues($this->entity, $entityId, $this->companyId, $this->definitions);

            foreach ($this->definitions as $definition) {
                $value = $map[$definition->code] ?? null;

                if ($value === null || $value === '') {
                    continue;
                }

                $rows->push([$this->entity, $entityId, $definition->code, $this->cell($value)]);

                if ($rows->count() >= CustomFieldSpreadsheet::MAX_EXPORT_ROWS) {
                    return $rows;
                }
            }
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return CustomFieldSpreadsheet::VALUE_COLUMNS;
    }

    private function cell(mixed $value): mixed
    {
        return is_bool($value) ? ($value ? 1 : 0) : $value;
    }
}
