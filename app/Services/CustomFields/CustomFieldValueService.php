<?php

namespace App\Services\CustomFields;

use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Penyimpanan dan pembacaan nilai field kustom bertipe (T6A-PR2, #1414).
 *
 * - Anti-IDOR: definisi di-resolve HANYA dalam `company_id` yang diberikan pemanggil. Kode yang tidak ada,
 *   milik perusahaan lain, atau nonaktif menghasilkan pesan 422 yang sama (tanpa oracle keberadaan).
 * - Validasi ketat per tipe. Decimal dan number TIDAK memakai float: input harus string/int dan dihitung
 *   dengan BCMath. Float ditolak agar presisi tidak hilang di jalur JSON.
 * - Nilai kosong (null / string kosong) menghapus baris nilai; definisi `required` menolaknya.
 * - Upsert per (definisi, entity, entity_id): tidak ada duplikat.
 */
final class CustomFieldValueService
{
    /** Batas byte kolom `value_text` (TEXT). */
    public const MAX_TEXT_BYTES = 65535;

    /** Digit bulat maksimum: DECIMAL(18,6) menyisakan 12 digit di depan koma. */
    private const MAX_INTEGER_DIGITS = 12;

    /** Skala maksimum sesuai kolom DECIMAL(18,6). */
    private const MAX_DECIMAL_SCALE = 6;

    private const DEFAULT_DECIMAL_PLACES = 2;

    /**
     * Simpan nilai untuk satu record. Kunci `$values` adalah `code` definisi. Seluruh nilai divalidasi
     * dulu; bila ada yang salah, tidak ada yang ditulis (all-or-nothing).
     *
     * @param  array<string, mixed>  $values
     * @return array<string, int|string|bool|null> nilai terbaru per code (lihat `getValues`)
     *
     * @throws ValidationException 422 dengan kunci `values.{code}`
     */
    public function setValues(array $values, string $entity, int $entityId, int $companyId): array
    {
        $this->assertEntity($entity);

        $definitions = CustomFieldDefinition::query()
            ->where('company_id', $companyId)
            ->where('entity', $entity)
            ->where('is_active', true)
            ->whereIn('code', array_map(strval(...), array_keys($values)))
            ->get()
            ->keyBy('code');

        $writes = [];

        foreach ($values as $code => $raw) {
            $definition = $definitions->get((string) $code);

            if (! $definition instanceof CustomFieldDefinition) {
                $this->fail('values.' . $code, 'custom_fields.value_unknown_field');
            }

            $writes[$definition->id] = $this->normalize($definition, $raw);
        }

        DB::transaction(function () use ($writes, $entity, $entityId): void {
            $now = Carbon::now();

            foreach ($writes as $definitionId => $columns) {
                if ($columns === null) {
                    CustomFieldValue::query()
                        ->where('custom_field_definition_id', $definitionId)
                        ->where('entity', $entity)
                        ->where('entity_id', $entityId)
                        ->delete();

                    continue;
                }

                CustomFieldValue::query()->upsert(
                    [[
                        'custom_field_definition_id' => $definitionId,
                        'entity' => $entity,
                        'entity_id' => $entityId,
                        ...$columns,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]],
                    ['custom_field_definition_id', 'entity', 'entity_id'],
                    [...array_keys($columns), 'updated_at'],
                );
            }
        });

        return $this->getValues($entity, $entityId, $companyId);
    }

    /**
     * Baca nilai bertipe untuk satu record: map `code => nilai` untuk semua definisi AKTIF perusahaan dan
     * entity tersebut. Definisi tanpa nilai muncul dengan `null`.
     *
     * @param  EloquentCollection<int, CustomFieldDefinition>|null  $definitions  definisi aktif yang sudah dimuat (opsional)
     * @return array<string, int|string|bool|null>
     */
    public function getValues(string $entity, int $entityId, int $companyId, ?EloquentCollection $definitions = null): array
    {
        $this->assertEntity($entity);

        // Pemanggil yang sudah memuat definisi (mis. resource index) memberikannya agar tidak query per baris.
        $definitions ??= CustomFieldDefinition::query()
            ->where('company_id', $companyId)
            ->where('entity', $entity)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $stored = CustomFieldValue::query()
            ->where('entity', $entity)
            ->where('entity_id', $entityId)
            ->whereIn('custom_field_definition_id', $definitions->modelKeys())
            ->get()
            ->keyBy('custom_field_definition_id');

        $result = [];

        foreach ($definitions as $definition) {
            $row = $stored->get($definition->id);
            $result[$definition->code] = $row instanceof CustomFieldValue ? $this->toTyped($definition, $row) : null;
        }

        return $result;
    }

    /**
     * Nilai bertipe untuk satu baris tersimpan (dipakai pembacaan per definisi tanpa duplikasi logika tipe).
     */
    public function typedValue(CustomFieldDefinition $definition, CustomFieldValue $row): int|string|bool|null
    {
        return $this->toTyped($definition, $row);
    }

    /**
     * Apakah definisi masih punya nilai tersimpan. Dipakai guard hapus definisi (422) agar data pengguna
     * tidak hilang diam-diam; FK RESTRICT tetap menjadi pengaman terakhir.
     */
    public function definitionHasValues(int $definitionId): bool
    {
        return CustomFieldValue::query()
            ->where('custom_field_definition_id', $definitionId)
            ->exists();
    }

    /**
     * @return array<string, mixed>|null kolom bertipe siap upsert, atau null bila nilai dihapus
     */
    private function normalize(CustomFieldDefinition $definition, mixed $raw): ?array
    {
        $field = 'values.' . $definition->code;

        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            if ($definition->required) {
                $this->fail($field, 'custom_fields.value_required');
            }

            return null;
        }

        $rules = is_array($definition->validation) ? $definition->validation : [];

        return match ($definition->type) {
            CustomFieldDefinition::TYPE_TEXT => $this->textColumns($field, $raw, $rules),
            CustomFieldDefinition::TYPE_NUMBER => $this->numberColumns($field, $raw, $rules),
            CustomFieldDefinition::TYPE_DECIMAL => $this->decimalColumns($field, $raw, $rules, $this->decimalScale($rules)),
            CustomFieldDefinition::TYPE_DATE => $this->dateColumns($field, $raw, $rules),
            CustomFieldDefinition::TYPE_BOOLEAN => $this->booleanColumns($field, $raw),
            CustomFieldDefinition::TYPE_SELECT => $this->selectColumns($field, $raw, $definition->options),
            CustomFieldDefinition::TYPE_RELATION => $this->relationColumns($field, $raw),
            default => $this->fail($field, 'custom_fields.value_type_unsupported'),
        };
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function textColumns(string $field, mixed $raw, array $rules): array
    {
        if (! is_string($raw)) {
            $this->fail($field, 'custom_fields.value_text_invalid');
        }

        $text = trim($raw);

        if (strlen($text) > self::MAX_TEXT_BYTES) {
            $this->fail($field, 'custom_fields.value_text_too_long', ['max' => self::MAX_TEXT_BYTES]);
        }

        $length = mb_strlen($text);
        $min = $this->numericBound($rules, 'min_length');
        $max = $this->numericBound($rules, 'max_length');

        if ($min !== null && $length < (int) $min) {
            $this->fail($field, 'custom_fields.value_text_too_short', ['min' => (int) $min]);
        }

        if ($max !== null && $length > (int) $max) {
            $this->fail($field, 'custom_fields.value_text_too_long', ['max' => (int) $max]);
        }

        return $this->columns(['value_text' => $text]);
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function numberColumns(string $field, mixed $raw, array $rules): array
    {
        $integer = $this->integerString($raw);

        if ($integer === null) {
            $this->fail($field, 'custom_fields.value_number_invalid');
        }

        $this->assertWithinBounds($field, $integer, $rules, 0);

        return $this->columns(['value_number' => $integer]);
    }

    /**
     * Decimal selalu lewat BCMath. Input berupa string/int; float ditolak (presisi JSON tidak aman).
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function decimalColumns(string $field, mixed $raw, array $rules, int $scale): array
    {
        $text = match (true) {
            is_int($raw) => (string) $raw,
            is_string($raw) => trim($raw),
            default => null,
        };

        if ($text === null || preg_match('/^-?\d{1,' . self::MAX_INTEGER_DIGITS . '}(?:\.\d+)?$/', $text) !== 1) {
            $this->fail($field, 'custom_fields.value_decimal_invalid');
        }

        $fraction = explode('.', $text, 2)[1] ?? '';

        if (strlen($fraction) > $scale) {
            $this->fail($field, 'custom_fields.value_decimal_scale', ['scale' => $scale]);
        }

        $normalized = bcadd($text, '0', $scale);

        $this->assertWithinBounds($field, $normalized, $rules, $scale);

        return $this->columns(['value_number' => bcadd($normalized, '0', self::MAX_DECIMAL_SCALE)]);
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function dateColumns(string $field, mixed $raw, array $rules): array
    {
        if (! is_string($raw) || ! $this->isIsoDate($raw)) {
            $this->fail($field, 'custom_fields.value_date_invalid');
        }

        $min = $rules['min_date'] ?? null;
        $max = $rules['max_date'] ?? null;

        if (is_string($min) && $this->isIsoDate($min) && $raw < $min) {
            $this->fail($field, 'custom_fields.value_date_out_of_range');
        }

        if (is_string($max) && $this->isIsoDate($max) && $raw > $max) {
            $this->fail($field, 'custom_fields.value_date_out_of_range');
        }

        return $this->columns(['value_date' => $raw]);
    }

    /**
     * @return array<string, mixed>
     */
    private function booleanColumns(string $field, mixed $raw): array
    {
        $bool = match (true) {
            $raw === true, $raw === 1, $raw === '1', $raw === 'true' => true,
            $raw === false, $raw === 0, $raw === '0', $raw === 'false' => false,
            default => null,
        };

        if ($bool === null) {
            $this->fail($field, 'custom_fields.value_boolean_invalid');
        }

        return $this->columns(['value_boolean' => $bool]);
    }

    /**
     * @param  array<array-key, mixed>|null  $options
     * @return array<string, mixed>
     */
    private function selectColumns(string $field, mixed $raw, ?array $options): array
    {
        $allowed = is_array($options['values'] ?? null) ? $options['values'] : [];

        if (! is_string($raw) || ! in_array($raw, $allowed, true)) {
            $this->fail($field, 'custom_fields.value_option_invalid');
        }

        return $this->columns(['value_text' => $raw]);
    }

    /**
     * Relasi disimpan sebagai id numerik di `value_number`. Pemeriksaan keberadaan/perusahaan target
     * memerlukan resolver per entity (lihat catatan di PR); di sini hanya bentuk id yang divalidasi.
     *
     * @return array<string, mixed>
     */
    private function relationColumns(string $field, mixed $raw): array
    {
        $id = match (true) {
            is_int($raw) => $raw,
            is_string($raw) && ctype_digit($raw) => (int) $raw,
            default => 0,
        };

        if ($id <= 0 || strlen((string) $id) > self::MAX_INTEGER_DIGITS) {
            $this->fail($field, 'custom_fields.value_relation_invalid');
        }

        return $this->columns(['value_number' => (string) $id]);
    }

    private function toTyped(CustomFieldDefinition $definition, CustomFieldValue $row): int|string|bool|null
    {
        return match ($definition->type) {
            CustomFieldDefinition::TYPE_TEXT, CustomFieldDefinition::TYPE_SELECT => $row->value_text,
            CustomFieldDefinition::TYPE_NUMBER, CustomFieldDefinition::TYPE_RELATION => $row->value_number === null
                ? null
                : (int) $row->value_number,
            CustomFieldDefinition::TYPE_DECIMAL => $row->value_number === null
                ? null
                : bcadd((string) $row->value_number, '0', $this->decimalScale(
                    is_array($definition->validation) ? $definition->validation : [],
                )),
            CustomFieldDefinition::TYPE_DATE => $row->value_date?->format('Y-m-d'),
            CustomFieldDefinition::TYPE_BOOLEAN => $row->value_boolean,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function assertWithinBounds(string $field, string $value, array $rules, int $scale): void
    {
        $min = $this->numericBound($rules, 'min');
        $max = $this->numericBound($rules, 'max');

        if ($min !== null && bccomp($value, $min, $scale) < 0) {
            $this->fail($field, 'custom_fields.value_out_of_range', ['min' => $min, 'max' => $max ?? '']);
        }

        if ($max !== null && bccomp($value, $max, $scale) > 0) {
            $this->fail($field, 'custom_fields.value_out_of_range', ['min' => $min ?? '', 'max' => $max]);
        }
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function numericBound(array $rules, string $key): ?string
    {
        $bound = $rules[$key] ?? null;

        if ((! is_int($bound) && ! is_float($bound) && ! is_string($bound)) || ! is_numeric($bound)) {
            return null;
        }

        return (string) $bound;
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function decimalScale(array $rules): int
    {
        $places = $rules['decimal_places'] ?? self::DEFAULT_DECIMAL_PLACES;

        return is_numeric($places)
            ? min(max((int) $places, 0), self::MAX_DECIMAL_SCALE)
            : self::DEFAULT_DECIMAL_PLACES;
    }

    private function integerString(mixed $raw): ?string
    {
        if (is_int($raw)) {
            $text = (string) $raw;
        } elseif (is_string($raw) && preg_match('/^-?\d+$/', trim($raw)) === 1) {
            $text = trim($raw);
        } else {
            return null;
        }

        return strlen(ltrim($text, '-')) > self::MAX_INTEGER_DIGITS ? null : $text;
    }

    private function isIsoDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /**
     * @param  array<string, mixed>  $set
     * @return array<string, mixed>
     */
    private function columns(array $set): array
    {
        return array_replace([
            'value_text' => null,
            'value_number' => null,
            'value_date' => null,
            'value_boolean' => null,
            'value_json' => null,
        ], $set);
    }

    private function assertEntity(string $entity): void
    {
        if (! in_array($entity, CustomFieldDefinition::ENTITIES, true)) {
            throw new InvalidArgumentException("Unsupported custom field entity: {$entity}");
        }
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    private function fail(string $field, string $translationKey, array $replace = []): never
    {
        throw ValidationException::withMessages([$field => [__($translationKey, $replace)]]);
    }
}
