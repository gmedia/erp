<?php

namespace App\Http\Requests\CustomFields;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\CustomFieldDefinition;
use Closure;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Validasi body `PUT /api/custom-field-values/{entity}/{entityId}` (T6A-PR3, #1415).
 *
 * Bentuk: `values: [{definition_id|code, value}]`. Hanya kunci `definition_id`, `code`, `value` yang
 * diterima per item (kunci lain ditolak: tidak ada kunci sembarang). Validasi TIPE nilai tetap dijalankan
 * `CustomFieldValueService` (BCMath, pesan terlokalisasi). Definisi harus milik perusahaan aktif dan
 * entity yang sama; selain itu 422 seragam (tanpa oracle keberadaan lintas perusahaan).
 */
class SetCustomFieldValuesRequest extends AuthorizedFormRequest
{
    /** Batas jumlah item per request (mencegah beban tak terbatas). */
    public const MAX_ITEMS = 200;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'values' => ['required', 'array', 'min:1', 'max:' . self::MAX_ITEMS],
            'values.*' => ['required', 'array:definition_id,code,value'],
            'values.*.definition_id' => ['required_without:values.*.code', 'nullable', 'integer', 'min:1'],
            'values.*.code' => ['required_without:values.*.definition_id', 'nullable', 'string', 'max:60'],
            // `value` boleh null (menghapus nilai) namun kunci wajib ada. Tipe dicek service.
            'values.*.value' => ['present'],
        ];
    }

    /**
     * Definisi `definition_id` duplikat atau tidak dikenal perusahaan aktif ditolak 422 seragam.
     * Pemeriksaan keberadaan dilakukan oleh controller lewat `resolveCodes()`.
     *
     * @return list<Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $items = $this->input('values');

            if (! is_array($items)) {
                return;
            }

            $seen = [];

            foreach ($items as $index => $item) {
                if (! is_array($item)) {
                    continue;
                }

                $key = isset($item['definition_id']) ? 'id:' . $item['definition_id'] : 'code:' . ($item['code'] ?? '');

                if (isset($seen[$key])) {
                    $validator->errors()->add("values.{$index}", __('custom_fields.value_duplicate'));
                }

                $seen[$key] = true;
            }
        }];
    }

    /**
     * Ubah item `values` menjadi map `code => value` yang dipakai `CustomFieldValueService::setValues()`.
     * `definition_id` dipetakan ke `code` HANYA dalam `$allowedDefinitions` (perusahaan + entity aktif).
     *
     * @param  array<int, CustomFieldDefinition>  $allowedDefinitions
     * @return array<string, mixed>
     *
     * @throws ValidationException 422 seragam untuk id/code asing
     */
    public function valuesByCode(array $allowedDefinitions): array
    {
        $byId = [];
        $byCode = [];

        foreach ($allowedDefinitions as $definition) {
            $byId[$definition->id] = $definition->code;
            $byCode[$definition->code] = true;
        }

        $result = [];

        foreach ($this->input('values', []) as $item) {
            if (isset($item['definition_id'])) {
                $code = $byId[(int) $item['definition_id']] ?? null;

                if ($code === null) {
                    throw ValidationException::withMessages([
                        'values' => [__('custom_fields.value_unknown_field')],
                    ]);
                }
            } else {
                $code = (string) ($item['code'] ?? '');

                if (! isset($byCode[$code])) {
                    throw ValidationException::withMessages([
                        'values' => [__('custom_fields.value_unknown_field')],
                    ]);
                }
            }

            $result[$code] = $item['value'] ?? null;
        }

        return $result;
    }
}
