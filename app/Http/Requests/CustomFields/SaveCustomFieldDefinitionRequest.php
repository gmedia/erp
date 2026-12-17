<?php

namespace App\Http\Requests\CustomFields;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\CustomFieldDefinition;
use App\Services\CustomFields\CustomFieldFormulaEvaluator;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi definisi field kustom (T6A-PR1, #1413; v2 #1637).
 *
 * - `company_id` dan `ulid` tidak boleh dikirim klien. company_id diisi perusahaan aktif oleh controller.
 * - `entity` dan `type` dibatasi whitelist konstanta model. Tidak ada nama tabel dari input.
 * - `options`/`validation`/`visibility_rule` hanya menerima kunci yang di-whitelist per tipe.
 * - Kontrak tipe & dependensi acyclic divalidasi lewat `CustomFieldDefinition` (dipakai juga oleh impor).
 * - Kode unik per (perusahaan aktif, entity). Diperiksa di `after()` agar hanya memakai perusahaan aktif.
 */
class SaveCustomFieldDefinitionRequest extends AuthorizedFormRequest
{
    /** Pola kode field: huruf kecil, angka, underscore; 2–60 karakter. */
    public const CODE_PATTERN = CustomFieldDefinition::CODE_PATTERN;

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
            // Hanya kunci opsi yang dikenal yang lolos validasi per tipe. Kunci lain ditolak kontrak.
            'options.values' => ['sometimes', 'array', 'max:' . self::MAX_SELECT_OPTIONS],
            'options.entity' => ['sometimes', 'string', Rule::in(CustomFieldDefinition::RELATION_ENTITIES)],
            'options.source_field_code' => ['sometimes', 'string', 'max:60'],
            'options.target_attribute' => ['sometimes', 'string', 'max:60'],
            'options.formula' => ['sometimes', 'string', 'max:' . CustomFieldFormulaEvaluator::MAX_LENGTH],
            'options.scale' => ['sometimes', 'integer', 'between:0,6'],
            'validation' => ['nullable', 'array'],
            'visibility_rule' => ['nullable', 'array:field_code,operator,value'],
            'visibility_rule.field_code' => ['required_with:visibility_rule', 'string', 'max:60'],
            'visibility_rule.operator' => ['required_with:visibility_rule', 'string', Rule::in(['eq', 'neq', 'in', 'truthy', 'falsy'])],
            'visibility_rule.value' => ['sometimes', 'nullable'],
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
        $current = $this->route('custom_field');
        $current = $current instanceof CustomFieldDefinition ? $current : null;

        $data = [
            'type' => $this->input('type', $current?->type),
            'entity' => $this->input('entity', $current?->entity),
            'options' => $this->has('options') ? $this->input('options') : $current?->options,
            'validation' => $this->has('validation') ? $this->input('validation') : $current?->validation,
            'visibility_rule' => $this->has('visibility_rule') ? $this->input('visibility_rule') : $current?->visibility_rule,
        ];

        $companyId = app(CompanyScopeResolver::class)->resolve($this);
        $errors = CustomFieldDefinition::contractErrors($data, $current, $companyId);

        foreach ($errors as $field => $keys) {
            foreach ($keys as $key) {
                $validator->errors()->add($field, __($key));
            }
        }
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
