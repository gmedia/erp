<?php

namespace App\Http\Requests\CustomFields;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\CustomFieldDefinition;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi definisi field kustom (T6A-PR1, #1413).
 *
 * - `company_id` dan `ulid` tidak boleh dikirim klien. company_id diisi perusahaan aktif oleh controller.
 * - `entity` dan `type` dibatasi whitelist konstanta model. Tidak ada nama tabel dari input.
 * - `options`/`validation` hanya menerima kunci yang di-whitelist per tipe (tidak ada kunci sembarang).
 * - Kode unik per (perusahaan aktif, entity). Diperiksa di `after()` agar hanya memakai perusahaan aktif.
 */
class SaveCustomFieldDefinitionRequest extends AuthorizedFormRequest
{
    /** Pola kode field: huruf kecil, angka, underscore; 2–60 karakter. */
    public const CODE_PATTERN = '/^[a-z][a-z0-9_]{1,59}$/';

    /** Batas jumlah opsi select. */
    public const MAX_SELECT_OPTIONS = 100;

    /**
     * Kunci `validation` yang diizinkan per tipe. Tipe lain tidak boleh membawa `validation`.
     *
     * @var array<string, list<string>>
     */
    public const VALIDATION_KEYS = [
        CustomFieldDefinition::TYPE_TEXT => ['min_length', 'max_length'],
        CustomFieldDefinition::TYPE_NUMBER => ['min', 'max'],
        CustomFieldDefinition::TYPE_DECIMAL => ['min', 'max', 'decimal_places'],
        CustomFieldDefinition::TYPE_DATE => ['min_date', 'max_date'],
    ];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $required = $this->isMethod('put') || $this->isMethod('patch') ? 'sometimes' : 'required';

        return [
            'entity' => [$required, 'string', Rule::in(CustomFieldDefinition::ENTITIES)],
            'code' => [$required, 'string', 'regex:' . self::CODE_PATTERN],
            'label' => [$required, 'string', 'max:150'],
            'type' => [$required, 'string', Rule::in(CustomFieldDefinition::TYPES)],
            'options' => ['nullable', 'array'],
            // Hanya kunci opsi yang dikenal yang lolos validasi (select: values; relation: entity). Kunci lain ditolak.
            'options.values' => ['sometimes', 'array', 'max:' . self::MAX_SELECT_OPTIONS],
            'options.entity' => ['sometimes', 'string', Rule::in(CustomFieldDefinition::RELATION_ENTITIES)],
            'validation' => ['nullable', 'array'],
            'required' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'company_id' => ['prohibited'],
            'ulid' => ['prohibited'],
        ];
    }

    /**
     * @return list<Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $this->validateTypeContract($validator);
            $this->ensureUniqueCode($validator);
        }];
    }

    private function validateTypeContract(Validator $validator): void
    {
        $type = $this->input('type');
        $options = $this->input('options');
        $validation = $this->input('validation');

        // Pada update, `type` boleh tidak dikirim: pakai tipe tersimpan dari route.
        $current = $this->route('custom_field');
        if ($type === null && $current instanceof CustomFieldDefinition) {
            $type = $current->type;
        }

        if (! is_string($type) || ! in_array($type, CustomFieldDefinition::TYPES, true)) {
            return; // ditangani rules `type`.
        }

        $optionsArray = is_array($options) ? $options : [];

        if ($type === CustomFieldDefinition::TYPE_SELECT) {
            $values = $optionsArray['values'] ?? null;

            if (! is_array($values) || $values === []) {
                $validator->errors()->add('options', __('custom_fields.options_required_for_select'));
            } else {
                foreach ($values as $value) {
                    if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 150) {
                        $validator->errors()->add('options', __('custom_fields.options_value_invalid'));
                        break;
                    }
                }
            }
        } elseif ($type === CustomFieldDefinition::TYPE_RELATION) {
            $target = $optionsArray['entity'] ?? null;

            if (! is_string($target) || ! in_array($target, CustomFieldDefinition::RELATION_ENTITIES, true)) {
                $validator->errors()->add('options.entity', __('custom_fields.relation_entity_invalid'));
            }
        } elseif ($optionsArray !== []) {
            // `options` hanya relevan untuk select (values) dan relation (entity).
            $validator->errors()->add('options', __('custom_fields.options_not_allowed_for_type'));
        }

        if (is_array($validation)) {
            $allowed = self::VALIDATION_KEYS[$type] ?? [];

            if (array_diff(array_keys($validation), $allowed) !== []) {
                $validator->errors()->add('validation', __('custom_fields.validation_key_not_allowed'));
            } elseif (! $this->validationValuesAreScalar($validation)) {
                $validator->errors()->add('validation', __('custom_fields.validation_value_invalid'));
            }
        } elseif ($validation !== null) {
            $validator->errors()->add('validation', __('custom_fields.validation_key_not_allowed'));
        }

    }

    /**
     * Nilai `validation` harus skalar numerik/string (bukan array/objek bersarang).
     *
     * @param  array<array-key, mixed>  $validation
     */
    private function validationValuesAreScalar(array $validation): bool
    {
        foreach ($validation as $value) {
            if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
                return false;
            }
        }

        return true;
    }

    private function ensureUniqueCode(Validator $validator): void
    {
        $code = $this->input('code');
        $entity = $this->input('entity');
        if (! is_string($code) || $code === '') {
            return;
        }

        $current = $this->route('custom_field');
        $companyId = app(CompanyScopeResolver::class)->resolve($this);
        if ($companyId === null) {
            return;
        }

        if (! is_string($entity)) {
            $entity = $current instanceof CustomFieldDefinition ? $current->entity : null;
        }
        if (! is_string($entity)) {
            return;
        }

        $taken = CustomFieldDefinition::query()
            ->where('company_id', $companyId)
            ->where('entity', $entity)
            ->where('code', $code)
            ->when($current instanceof Model, fn ($query) => $query->whereKeyNot($current->getKey()))
            ->exists();

        if ($taken) {
            $validator->errors()->add('code', __('custom_fields.code_taken'));
        }
    }
}
