<?php

namespace App\Imports\CustomFields;

use App\Http\Requests\CustomFields\SaveCustomFieldDefinitionRequest;
use App\Models\CustomFieldDefinition;
use App\Services\CustomFields\CustomFieldSpreadsheet;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Throwable;

/**
 * Impor definisi field kustom dari Excel (T6A-PR7, #1419).
 *
 * - Idempoten: kunci identitas `(company_id, entity, code)`. Baris yang cocok di-update, bukan diduplikasi.
 * - Aturan sama dengan API (`SaveCustomFieldDefinitionRequest`): whitelist entity/type, pola code,
 *   options select/relation, dan kunci `validation` per tipe. Baris tidak valid dilaporkan, baris lain tetap.
 * - Setiap baris memakai savepoint sendiri, sehingga satu kegagalan tidak membatalkan baris valid.
 */
class CustomFieldDefinitionImport implements SkipsEmptyRows, ToCollection, WithHeadingRow
{
    /** @var list<array{row: int, message: string}> */
    public array $errors = [];

    public int $created = 0;

    public int $updated = 0;

    public function __construct(private readonly int $companyId) {}

    public function collection(Collection $rows): void
    {
        CustomFieldSpreadsheet::assertWithinRowLimit($rows->count());

        // `row` = nomor baris data 1-based (header tidak dihitung). Baris kosong dilewati `SkipsEmptyRows`
        // sebelum sampai ke sini, sehingga nomor ini stabil dan mudah dicocokkan dengan urutan data.
        foreach ($rows->values() as $index => $row) {
            $this->importRow(is_array($row) ? $row : $row->toArray(), $index + 1);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function importRow(array $row, int $line): void
    {
        $data = $this->normalize($row);

        if ($data === null) {
            $this->errors[] = ['row' => $line, 'message' => __('custom_fields.import_json_invalid')];

            return;
        }

        $validator = Validator::make($data, $this->rules());

        if ($validator->fails()) {
            $this->errors[] = ['row' => $line, 'message' => $validator->errors()->first()];

            return;
        }

        $typeError = $this->typeContractError($data);

        if ($typeError !== null) {
            $this->errors[] = ['row' => $line, 'message' => __($typeError)];

            return;
        }

        try {
            DB::transaction(function () use ($data): void {
                $existing = CustomFieldDefinition::query()
                    ->where('company_id', $this->companyId)
                    ->where('entity', $data['entity'])
                    ->where('code', $data['code'])
                    ->first();

                if ($existing === null) {
                    CustomFieldDefinition::query()->create([...$data, 'company_id' => $this->companyId]);
                    $this->created++;

                    return;
                }

                $existing->update($data);
                $this->updated++;
            });
        } catch (Throwable) {
            $this->errors[] = ['row' => $line, 'message' => __('custom_fields.import_row_failed')];
        }
    }

    /**
     * Ubah nilai sel mentah menjadi bentuk yang dipakai aturan validasi. `null` bila JSON pada sel rusak.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function normalize(array $row): ?array
    {
        $options = $this->decodeJson($row['options'] ?? null);
        $validation = $this->decodeJson($row['validation'] ?? null);

        if ($options === false || $validation === false) {
            return null;
        }

        return [
            'entity' => CustomFieldSpreadsheet::text($row['entity'] ?? null),
            'code' => CustomFieldSpreadsheet::text($row['code'] ?? null),
            'label' => CustomFieldSpreadsheet::text($row['label'] ?? null),
            'type' => CustomFieldSpreadsheet::text($row['type'] ?? null),
            'options' => $options,
            'validation' => $validation,
            'required' => CustomFieldSpreadsheet::toBool($row['required'] ?? 0) ?? false,
            'is_active' => CustomFieldSpreadsheet::toBool($row['is_active'] ?? 1) ?? true,
            'sort_order' => ($row['sort_order'] ?? null) === null || $row['sort_order'] === ''
                ? 0
                : (int) $row['sort_order'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return [
            'entity' => ['required', 'string', 'in:' . implode(',', CustomFieldDefinition::ENTITIES)],
            'code' => ['required', 'string', 'regex:' . SaveCustomFieldDefinitionRequest::CODE_PATTERN],
            'label' => ['required', 'string', 'max:150'],
            'type' => ['required', 'string', 'in:' . implode(',', CustomFieldDefinition::TYPES)],
            'options' => ['nullable', 'array'],
            'validation' => ['nullable', 'array'],
            'required' => ['boolean'],
            'is_active' => ['boolean'],
            'sort_order' => ['integer', 'min:0', 'max:65535'],
        ];
    }

    /**
     * Aturan kontrak tipe (sama dengan SaveCustomFieldDefinitionRequest::validateTypeContract).
     *
     * @param  array<string, mixed>  $data
     */
    private function typeContractError(array $data): ?string
    {
        $options = is_array($data['options']) ? $data['options'] : [];
        $validation = $data['validation'];
        $type = (string) $data['type'];

        if ($type === CustomFieldDefinition::TYPE_SELECT) {
            $values = $options['values'] ?? null;

            if (! is_array($values) || $values === []) {
                return 'custom_fields.options_required_for_select';
            }

            foreach ($values as $value) {
                if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 150) {
                    return 'custom_fields.options_value_invalid';
                }
            }
        } elseif ($type === CustomFieldDefinition::TYPE_RELATION) {
            $target = $options['entity'] ?? null;

            if (! is_string($target) || ! in_array($target, CustomFieldDefinition::RELATION_ENTITIES, true)) {
                return 'custom_fields.relation_entity_invalid';
            }
        } elseif ($options !== []) {
            return 'custom_fields.options_not_allowed_for_type';
        }

        if (is_array($validation)) {
            $allowed = SaveCustomFieldDefinitionRequest::VALIDATION_KEYS[$type] ?? [];

            if (array_diff(array_keys($validation), $allowed) !== []) {
                return 'custom_fields.validation_key_not_allowed';
            }

            foreach ($validation as $value) {
                if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
                    return 'custom_fields.validation_value_invalid';
                }
            }
        }

        return null;
    }

    /**
     * JSON di sel: kosong -> null; JSON objek/array valid -> array; JSON rusak atau skalar -> false (ditolak).
     *
     * @return array<array-key, mixed>|null|false
     */
    private function decodeJson(mixed $raw): array|null|false
    {
        $text = CustomFieldSpreadsheet::text($raw);

        if ($text === null) {
            return null;
        }

        $decoded = json_decode($text, true);

        return is_array($decoded) ? $decoded : false;
    }
}
