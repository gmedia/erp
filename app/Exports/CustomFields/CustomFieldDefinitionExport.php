<?php

namespace App\Exports\CustomFields;

use App\Exports\Concerns\WritesTextCells;
use App\Models\CustomFieldDefinition;
use App\Services\CustomFields\CustomFieldSpreadsheet;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * Ekspor definisi field kustom (T6A-PR7, #1419). Hanya perusahaan aktif; kolom sama dengan format impor.
 */
class CustomFieldDefinitionExport implements FromQuery, WithCustomValueBinder, WithHeadings, WithMapping
{
    use WritesTextCells;

    /**
     * @param  int  $companyId  perusahaan aktif (wajib; tidak diambil dari input)
     * @param  string|null  $entity  filter entity opsional (sudah divalidasi whitelist)
     */
    public function __construct(
        private readonly int $companyId,
        private readonly ?string $entity = null,
    ) {}

    public function query(): Builder
    {
        return CustomFieldDefinition::query()
            ->where('company_id', $this->companyId)
            ->when($this->entity !== null, fn (Builder $query) => $query->where('entity', $this->entity))
            ->orderBy('entity')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit(CustomFieldSpreadsheet::MAX_EXPORT_ROWS);
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return CustomFieldSpreadsheet::DEFINITION_COLUMNS;
    }

    /**
     * @param  CustomFieldDefinition  $row
     * @return list<mixed>
     */
    public function map($row): array
    {
        return [
            $row->entity,
            $row->code,
            $row->label,
            $row->type,
            $this->encodeJson($row->options),
            $this->encodeJson($row->validation),
            $row->required ? 1 : 0,
            $row->is_active ? 1 : 0,
            $row->sort_order,
        ];
    }

    /**
     * @param  array<array-key, mixed>|null  $value
     */
    private function encodeJson(?array $value): ?string
    {
        return $value === null || $value === [] ? null : json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
