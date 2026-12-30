<?php

namespace App\Services\CustomFields;

use App\Exceptions\ApiErrorException;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;
use App\Models\User;
use App\Support\Accounting\BcMath;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Penyimpanan dan pembacaan nilai field kustom bertipe (T6A-PR2, #1414; v2 #1637).
 *
 * - Anti-IDOR: definisi di-resolve HANYA dalam `company_id` yang diberikan pemanggil. Kode yang tidak ada,
 *   milik perusahaan lain, atau nonaktif menghasilkan pesan 422 yang sama (tanpa oracle keberadaan).
 * - Validasi ketat per tipe. Decimal dan number TIDAK memakai float: input harus string/int dan dihitung
 *   dengan BCMath. Float ditolak agar presisi tidak hilang di jalur JSON.
 * - Relasi memeriksa keberadaan + scope perusahaan/cabang target lewat `CustomFieldEntityLocator`.
 * - `multi_select` disimpan di `value_json`; `lookup` dan `calculated` bersifat read-only turunan.
 * - Nilai kosong (null / string kosong / array kosong) menghapus baris nilai; definisi `required` menolaknya
 *   kecuali `visibility_rule` sedang mengevaluasi false.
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
     * @return array<string, mixed> nilai terbaru per code (lihat `getValues`)
     *
     * @throws ValidationException 422 dengan kunci `values.{code}`
     */
    public function setValues(array $values, string $entity, int $entityId, int $companyId, ?User $user = null): array
    {
        $this->assertEntity($entity);
        $user ??= $this->currentUser();

        $definitions = CustomFieldDefinition::query()
            ->where('company_id', $companyId)
            ->where('entity', $entity)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->keyBy('code');

        $this->assertDerivedModuleAccess($entity, $definitions, $user);

        $stored = CustomFieldValue::query()
            ->where('entity', $entity)
            ->where('entity_id', $entityId)
            ->whereIn('custom_field_definition_id', $definitions->pluck('id')->all())
            ->get()
            ->keyBy('custom_field_definition_id');

        $visibilityValues = [];

        foreach ($definitions as $definition) {
            $row = $stored->get($definition->id);
            $visibilityValues[$definition->code] = $row instanceof CustomFieldValue
                ? $this->toTyped($definition, $row)
                : null;
        }

        foreach ($values as $code => $raw) {
            $definition = $definitions->get((string) $code);

            if ($definition instanceof CustomFieldDefinition) {
                $visibilityValues[(string) $code] = $this->comparableValue($raw);
            }
        }

        $writes = [];

        foreach ($values as $code => $raw) {
            $definition = $definitions->get((string) $code);

            if (! $definition instanceof CustomFieldDefinition) {
                $this->fail('values.' . $code, 'custom_fields.value_unknown_field');
            }

            $writes[$definition->id] = $this->normalize($definition, $raw, $user, $companyId, $visibilityValues);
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

        return $this->getValues($entity, $entityId, $companyId, null, $user);
    }

    /**
     * Salin nilai tersimpan apa adanya ke record baru perusahaan yang sama. Tidak divalidasi ulang: nilai lama tetap
     * tersalin walau aturan definisinya sudah berubah atau definisinya nonaktif.
     *
     * @param  list<int>  $targetIds  record yang belum punya nilai
     */
    public function copyValues(string $entity, int $sourceId, array $targetIds): void
    {
        $this->assertEntity($entity);
        $now = Carbon::now();
        $rows = [];

        foreach (CustomFieldValue::query()->where('entity', $entity)->where('entity_id', $sourceId)->toBase()->get() as $value) {
            foreach ($targetIds as $targetId) {
                $rows[] = ['id' => null, 'entity_id' => $targetId, 'created_at' => $now, 'updated_at' => $now] + (array) $value;
            }
        }

        // Dipotong supaya jumlah parameter satu query tidak melewati batas database.
        foreach (array_chunk($rows, 500) as $chunk) {
            CustomFieldValue::query()->insert($chunk);
        }
    }

    /**
     * Baca nilai bertipe untuk satu record: map `code => nilai` untuk semua definisi AKTIF perusahaan dan
     * entity tersebut. Definisi tanpa nilai muncul dengan `null`. Field turunan (`lookup`, `calculated`)
     * dihitung saat baca memakai scope perusahaan + cabang pembaca.
     *
     * @param  EloquentCollection<int, CustomFieldDefinition>|null  $definitions  definisi aktif yang sudah dimuat (opsional)
     * @return array<string, mixed>
     */
    public function getValues(
        string $entity,
        int $entityId,
        int $companyId,
        ?EloquentCollection $definitions = null,
        ?User $user = null,
    ): array {
        $this->assertEntity($entity);
        $user ??= $this->currentUser();

        // Pemanggil yang sudah memuat definisi (mis. resource index) memberikannya agar tidak query per baris.
        $definitions ??= CustomFieldDefinition::query()
            ->where('company_id', $companyId)
            ->where('entity', $entity)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $this->assertDerivedModuleAccess($entity, $definitions, $user);

        $stored = CustomFieldValue::query()
            ->where('entity', $entity)
            ->where('entity_id', $entityId)
            ->whereIn('custom_field_definition_id', $definitions->modelKeys())
            ->get()
            ->keyBy('custom_field_definition_id');

        $storedTyped = [];

        foreach ($definitions as $definition) {
            $row = $stored->get($definition->id);
            $storedTyped[$definition->code] = $row instanceof CustomFieldValue
                ? $this->toTyped($definition, $row)
                : null;
        }

        $result = $this->resolveDerivedValues($entity, $entityId, $companyId, $definitions, $storedTyped, $user);

        if ($this->isSpreadsheetExportRequest()) {
            foreach ($definitions as $definition) {
                $value = $result[$definition->code] ?? null;

                if ($definition->type === CustomFieldDefinition::TYPE_MULTI_SELECT && is_array($value)) {
                    $result[$definition->code] = implode('|', array_map(strval(...), $value));
                }
            }
        }

        return $result;
    }

    /**
     * Nilai bertipe untuk satu baris tersimpan (dipakai pembacaan per definisi tanpa duplikasi logika tipe).
     */
    public function typedValue(CustomFieldDefinition $definition, CustomFieldValue $row): mixed
    {
        return $this->toTyped($definition, $row);
    }

    /**
     * Guard RBAC field turunan: lookup/calculated yang mengekspos atribut finansial host/target
     * mewajibkan izin modul entity terkait. Dipanggil controller sebelum baca/ekspor.
     *
     * @param  iterable<CustomFieldDefinition>  $definitions
     */
    public function assertDerivedModuleAccess(string $entity, iterable $definitions, ?User $user): void
    {
        $list = [];

        foreach ($definitions as $definition) {
            $list[] = $definition;
        }

        $byCode = [];

        foreach ($list as $definition) {
            $byCode[$definition->code] = $definition;
        }

        foreach ($list as $definition) {
            if ($definition->type === CustomFieldDefinition::TYPE_LOOKUP) {
                $options = is_array($definition->options) ? $definition->options : [];
                $sourceCode = $options['source_field_code'] ?? null;
                $attribute = $options['target_attribute'] ?? null;
                $source = is_string($sourceCode) ? ($byCode[$sourceCode] ?? null) : null;

                if (! $source instanceof CustomFieldDefinition
                    || $source->type !== CustomFieldDefinition::TYPE_RELATION) {
                    continue;
                }

                $targetEntity = is_array($source->options) ? ($source->options['entity'] ?? null) : null;

                if (is_string($targetEntity)
                    && is_string($attribute)
                    && CustomFieldEntityLocator::requiresModulePermissionForLookup($targetEntity, $attribute)) {
                    $this->assertModulePermission($user, $targetEntity);
                }

                continue;
            }

            if ($definition->type !== CustomFieldDefinition::TYPE_CALCULATED) {
                continue;
            }

            $options = is_array($definition->options) ? $definition->options : [];
            $formula = is_string($options['formula'] ?? null) ? $options['formula'] : '';
            $numericAttributes = CustomFieldEntityLocator::numericAttributes($entity);

            foreach ($this->formulaEvaluator()->referencedFields($formula) as $reference) {
                if (in_array($reference, $numericAttributes, true)
                    && CustomFieldEntityLocator::requiresModulePermissionForNumeric($entity, $reference)) {
                    $this->assertModulePermission($user, $entity);

                    break;
                }
            }
        }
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

    private function assertModulePermission(?User $user, string $entity): void
    {
        $permission = CustomFieldEntityLocator::modulePermission($entity);

        if ($permission === null) {
            return;
        }

        if ($user?->employee?->hasPermission($permission) !== true) {
            throw ApiErrorException::translated(
                403,
                'permission.denied',
                'You do not have permission to perform this action.',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $visibilityValues
     * @return array<string, mixed>|null kolom bertipe siap upsert, atau null bila nilai dihapus
     */
    private function normalize(
        CustomFieldDefinition $definition,
        mixed $raw,
        ?User $user,
        int $companyId,
        array $visibilityValues,
    ): ?array {
        $field = 'values.' . $definition->code;

        if (in_array($definition->type, [CustomFieldDefinition::TYPE_LOOKUP, CustomFieldDefinition::TYPE_CALCULATED], true)) {
            throw ApiErrorException::translated(422, 'custom_fields.read_only_derived_field', 'custom_fields.read_only_derived_field');
        }

        $isEmpty = $raw === null
            || (is_string($raw) && trim($raw) === '')
            || (is_array($raw) && $raw === []);

        if ($isEmpty) {
            if ($definition->required && $this->isVisible($definition, $visibilityValues)) {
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
            CustomFieldDefinition::TYPE_RELATION => $this->relationColumns($field, $raw, $definition->options, $user, $companyId),
            CustomFieldDefinition::TYPE_MULTI_SELECT => $this->multiSelectColumns($field, $raw, $definition->options),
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
     * Multi-select: array string unik dari allowlist `options.values`, disimpan di `value_json`.
     * Sel spreadsheet (jalur impor) boleh berupa `A|B`, `A,B`, atau array JSON.
     *
     * @param  array<array-key, mixed>|null  $options
     * @return array<string, mixed>
     */
    private function multiSelectColumns(string $field, mixed $raw, ?array $options): array
    {
        $allowed = is_array($options['values'] ?? null) ? $options['values'] : [];
        $values = $raw;

        if (is_string($raw) && $this->isSpreadsheetImportRequest()) {
            $trimmed = trim($raw);
            $decoded = str_starts_with($trimmed, '[') ? json_decode($trimmed, true) : null;

            if (is_array($decoded)) {
                $values = $decoded;
            } elseif (str_contains($trimmed, '|')) {
                $values = array_map(trim(...), explode('|', $trimmed));
            } elseif (str_contains($trimmed, ',')) {
                $values = array_map(trim(...), explode(',', $trimmed));
            } else {
                $values = [$trimmed];
            }
        }

        if (! is_array($values)) {
            $this->fail($field, 'custom_fields.value_multi_select_invalid');
        }

        $normalized = [];

        foreach ($values as $value) {
            if (! is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > 150) {
                $this->fail($field, 'custom_fields.value_multi_select_invalid');
            }

            $trimmed = trim($value);

            if (! in_array($trimmed, $allowed, true)) {
                $this->fail($field, 'custom_fields.value_option_invalid');
            }

            if (in_array($trimmed, $normalized, true)) {
                $this->fail($field, 'custom_fields.value_multi_select_duplicate');
            }

            $normalized[] = $trimmed;
        }

        if ($normalized === []) {
            $this->fail($field, 'custom_fields.value_multi_select_invalid');
        }

        return $this->columns(['value_json' => json_encode($normalized, JSON_UNESCAPED_UNICODE)]);
    }

    /**
     * Relasi disimpan sebagai id numerik di `value_number`. Target harus ada dan terlihat dalam
     * perusahaan + cabang penulis (422 seragam untuk missing/cross-tenant).
     *
     * @param  array<array-key, mixed>|null  $options
     * @return array<string, mixed>
     */
    private function relationColumns(string $field, mixed $raw, ?array $options, ?User $user, int $companyId): array
    {
        $id = match (true) {
            is_int($raw) => $raw,
            is_string($raw) && ctype_digit($raw) => (int) $raw,
            default => 0,
        };

        if ($id <= 0 || strlen((string) $id) > self::MAX_INTEGER_DIGITS) {
            $this->fail($field, 'custom_fields.value_relation_invalid');
        }

        $targetEntity = is_array($options) ? ($options['entity'] ?? null) : null;

        if ($user !== null) {
            if (! is_string($targetEntity) || $this->locator()->find($targetEntity, $id, $companyId, $user) === null) {
                $this->fail($field, 'custom_fields.value_relation_invalid');
            }
        }

        return $this->columns(['value_number' => (string) $id]);
    }

    private function toTyped(CustomFieldDefinition $definition, CustomFieldValue $row): mixed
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
            CustomFieldDefinition::TYPE_MULTI_SELECT => is_array($row->value_json)
                ? array_values(array_map(strval(...), $row->value_json))
                : null,
            default => null,
        };
    }

    /**
     * @param  EloquentCollection<int, CustomFieldDefinition>  $definitions
     * @param  array<string, mixed>  $storedTyped
     * @return array<string, mixed>
     */
    private function resolveDerivedValues(
        string $entity,
        int $entityId,
        int $companyId,
        EloquentCollection $definitions,
        array $storedTyped,
        ?User $user,
    ): array {
        $byCode = [];

        foreach ($definitions as $definition) {
            $byCode[$definition->code] = $definition;
        }

        $lookupRecords = $this->batchLookupRecords($definitions, $byCode, $storedTyped, $companyId, $user);
        $lookupResolved = [];

        foreach ($definitions as $definition) {
            if ($definition->type !== CustomFieldDefinition::TYPE_LOOKUP) {
                continue;
            }

            $lookupResolved[$definition->code] = $this->resolveLookupValue($definition, $byCode, $storedTyped, $lookupRecords);
        }

        $needsRecord = false;

        foreach ($definitions as $definition) {
            if ($definition->type === CustomFieldDefinition::TYPE_CALCULATED) {
                $needsRecord = true;
                break;
            }
        }

        $record = $needsRecord
            ? $this->locator()->find($entity, $entityId, $companyId, $user)
            : null;
        $memo = [];
        $visiting = [];
        $numericAttributes = CustomFieldEntityLocator::numericAttributes($entity);

        $resolveCode = function (string $code) use (
            &$resolveCode,
            &$memo,
            &$visiting,
            $byCode,
            $storedTyped,
            $lookupResolved,
            $record,
            $numericAttributes,
        ): mixed {
            if (array_key_exists($code, $memo)) {
                return $memo[$code];
            }

            $definition = $byCode[$code] ?? null;

            if (! $definition instanceof CustomFieldDefinition) {
                return null;
            }

            if ($definition->type === CustomFieldDefinition::TYPE_LOOKUP) {
                return $memo[$code] = $lookupResolved[$code] ?? null;
            }

            if ($definition->type !== CustomFieldDefinition::TYPE_CALCULATED) {
                return $memo[$code] = $storedTyped[$code] ?? null;
            }

            if (isset($visiting[$code])) {
                return null;
            }

            $visiting[$code] = true;
            $options = is_array($definition->options) ? $definition->options : [];
            $formula = is_string($options['formula'] ?? null) ? $options['formula'] : '';
            $variables = [];

            foreach ($this->formulaEvaluator()->referencedFields($formula) as $reference) {
                if (isset($byCode[$reference])) {
                    $variables[$reference] = $resolveCode($reference);
                } elseif ($record !== null && in_array($reference, $numericAttributes, true)) {
                    $variables[$reference] = $this->numericVariable($record->getAttribute($reference));
                } else {
                    $variables[$reference] = null;
                }
            }

            $scale = is_int($options['scale'] ?? null) ? max(0, min(6, $options['scale'])) : 2;
            $value = $this->formulaEvaluator()->evaluate($formula, $variables, $scale);
            unset($visiting[$code]);

            return $memo[$code] = $value;
        };

        $result = $storedTyped;

        foreach ($definitions as $definition) {
            if ($definition->type === CustomFieldDefinition::TYPE_LOOKUP) {
                $result[$definition->code] = $lookupResolved[$definition->code] ?? null;
            } elseif ($definition->type === CustomFieldDefinition::TYPE_CALCULATED) {
                $result[$definition->code] = $resolveCode($definition->code);
            }
        }

        return $result;
    }

    /**
     * @param  EloquentCollection<int, CustomFieldDefinition>  $definitions
     * @param  array<string, CustomFieldDefinition>  $byCode
     * @param  array<string, mixed>  $storedTyped
     * @return array<string, array<int, Model>>
     */
    private function batchLookupRecords(
        EloquentCollection $definitions,
        array $byCode,
        array $storedTyped,
        int $companyId,
        ?User $user,
    ): array {
        $groups = [];

        foreach ($definitions as $definition) {
            if ($definition->type !== CustomFieldDefinition::TYPE_LOOKUP) {
                continue;
            }

            $sourceCode = is_array($definition->options) ? ($definition->options['source_field_code'] ?? null) : null;
            $source = is_string($sourceCode) ? ($byCode[$sourceCode] ?? null) : null;

            if (! $source instanceof CustomFieldDefinition || $source->type !== CustomFieldDefinition::TYPE_RELATION) {
                continue;
            }

            $targetEntity = is_array($source->options) ? ($source->options['entity'] ?? null) : null;
            $id = $storedTyped[$sourceCode] ?? null;

            if (is_string($targetEntity) && is_int($id) && $id > 0) {
                $groups[$targetEntity][$id] = true;
            }
        }

        $records = [];

        foreach ($groups as $targetEntity => $ids) {
            $records[$targetEntity] = $this->locator()->findMany(
                $targetEntity,
                array_map(intval(...), array_keys($ids)),
                $companyId,
                $user,
            );
        }

        return $records;
    }

    /**
     * @param  array<string, CustomFieldDefinition>  $byCode
     * @param  array<string, mixed>  $storedTyped
     * @param  array<string, array<int, Model>>  $lookupRecords
     */
    private function resolveLookupValue(
        CustomFieldDefinition $definition,
        array $byCode,
        array $storedTyped,
        array $lookupRecords,
    ): mixed {
        $options = is_array($definition->options) ? $definition->options : [];
        $sourceCode = $options['source_field_code'] ?? null;
        $attribute = $options['target_attribute'] ?? null;
        $source = is_string($sourceCode) ? ($byCode[$sourceCode] ?? null) : null;

        if (! $source instanceof CustomFieldDefinition || $source->type !== CustomFieldDefinition::TYPE_RELATION) {
            return null;
        }

        $targetEntity = is_array($source->options) ? ($source->options['entity'] ?? null) : null;
        $id = $storedTyped[$sourceCode] ?? null;

        if (! is_string($targetEntity) || ! is_string($attribute) || ! is_int($id)) {
            return null;
        }

        if (! CustomFieldEntityLocator::isLookupAttributeAllowed($targetEntity, $attribute)) {
            return null;
        }

        $record = $lookupRecords[$targetEntity][$id] ?? null;

        if (! $record instanceof Model) {
            return null;
        }

        $value = $record->getAttribute($attribute);

        return is_scalar($value) ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function isVisible(CustomFieldDefinition $definition, array $values): bool
    {
        $rule = $definition->visibility_rule;

        if (! is_array($rule)) {
            return true;
        }

        $fieldCode = $rule['field_code'] ?? null;
        $operator = $rule['operator'] ?? null;

        if (! is_string($fieldCode) || ! is_string($operator)) {
            return true;
        }

        $actual = $values[$fieldCode] ?? null;
        $expected = $rule['value'] ?? null;

        return match ($operator) {
            'eq' => $this->valuesEqual($actual, $expected),
            'neq' => ! $this->valuesEqual($actual, $expected),
            'in' => is_array($expected) && $this->valueInList($actual, $expected),
            'truthy' => $this->isTruthy($actual),
            'falsy' => ! $this->isTruthy($actual),
            default => true,
        };
    }

    /**
     * @param  array<array-key, mixed>  $expected
     */
    private function valueInList(mixed $actual, array $expected): bool
    {
        if (is_array($actual)) {
            foreach ($actual as $item) {
                foreach ($expected as $candidate) {
                    if ($this->valuesEqual($item, $candidate)) {
                        return true;
                    }
                }
            }

            return false;
        }

        foreach ($expected as $candidate) {
            if ($this->valuesEqual($actual, $candidate)) {
                return true;
            }
        }

        return false;
    }

    private function valuesEqual(mixed $actual, mixed $expected): bool
    {
        if (is_bool($actual) || is_bool($expected)) {
            return $this->comparableValue($actual) === $this->comparableValue($expected);
        }

        if ($actual === null || $expected === null) {
            return $actual === $expected;
        }

        if (is_array($actual) || is_array($expected)) {
            return $actual === $expected;
        }

        return (string) $actual === (string) $expected;
    }

    private function isTruthy(mixed $value): bool
    {
        if ($value === null || $value === false || $value === '' || $value === 0 || $value === '0' || $value === []) {
            return false;
        }

        return true;
    }

    private function comparableValue(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value) || is_int($value) || is_array($value)) {
            return $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed === '') {
                return null;
            }

            if ($trimmed === 'true') {
                return true;
            }

            if ($trimmed === 'false') {
                return false;
            }

            return $trimmed;
        }

        return null;
    }

    private function numericVariable(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_string($value) && preg_match('/^-?(?:\d+(?:\.\d+)?|\.\d+)$/', trim($value)) === 1) {
            return trim($value);
        }

        if (is_float($value)) {
            $text = rtrim(rtrim(sprintf('%.8F', $value), '0'), '.');

            return $text === '' || $text === '-0' ? '0' : $text;
        }

        return null;
    }

    private function isSpreadsheetImportRequest(): bool
    {
        return request()->is('api/custom-field-values/import');
    }

    private function isSpreadsheetExportRequest(): bool
    {
        return request()->is('api/custom-field-values/export');
    }

    private function currentUser(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    private function locator(): CustomFieldEntityLocator
    {
        return app(CustomFieldEntityLocator::class);
    }

    private function formulaEvaluator(): CustomFieldFormulaEvaluator
    {
        return app(CustomFieldFormulaEvaluator::class);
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

        if (! is_int($bound) && ! is_float($bound) && ! is_string($bound)) {
            return null;
        }

        return BcMath::normalizeDecimalString($bound);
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
