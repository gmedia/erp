<?php

namespace App\Http\Requests\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\CustomFieldDefinition;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Integrasi aturan field kustom ke FormRequest entity (T6A-PR4, #1416).
 *
 * - Definisi di-resolve HANYA untuk perusahaan aktif dan entity milik request. Tanpa definisi aktif,
 *   `customFieldRules()` mengembalikan `[]` sehingga `rules()` identik dengan perilaku sebelumnya.
 * - Input dibaca dari kunci `custom_fields` (map `code => value`). Kunci itu hanya divalidasi bila ada
 *   definisi; selain itu diabaikan oleh pemanggil (tidak ada aturan atau error tambahan).
 * - Tipe dan batas mengikuti kontrak PR1/PR2 (`CustomFieldValueService` tetap menjadi sumber kebenaran
 *   penulisan). Aturan di sini hanya memberi pesan 422 dini yang konsisten dengan service.
 */
trait ValidatesCustomFields
{
    /**
     * Pisahkan `custom_fields` dari payload entity. Dipanggil controller sebelum `create`/`update`
     * entity agar kunci yang bukan kolom model tidak ikut tersimpan.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>|null nilai custom field yang dikirim, atau null bila tidak ada
     */
    public static function extractCustomFields(array &$validated): ?array
    {
        if (! array_key_exists('custom_fields', $validated)) {
            return null;
        }

        $values = $validated['custom_fields'];
        unset($validated['custom_fields']);

        return is_array($values) ? $values : null;
    }

    /**
     * Entity whitelist untuk FormRequest ini. Kosong = tidak ada integrasi custom field.
     */
    abstract protected function customFieldEntity(): string;

    /**
     * Aturan `custom_fields` dan `custom_fields.{code}` untuk definisi aktif entity pada perusahaan aktif.
     *
     * @return array<string, mixed>
     */
    protected function customFieldRules(): array
    {
        $definitions = $this->activeCustomFieldDefinitions();

        if ($definitions->isEmpty()) {
            return [];
        }

        $rules = ['custom_fields' => ['sometimes', 'nullable', 'array']];

        foreach ($definitions as $definition) {
            $rules['custom_fields.' . $definition->code] = $this->customFieldRuleFor($definition);
        }

        return $rules;
    }

    /**
     * @return Collection<int, CustomFieldDefinition>
     */
    private function activeCustomFieldDefinitions(): Collection
    {
        $companyId = $this->customFieldCompanyId();

        if ($companyId === null) {
            return collect();
        }

        return CustomFieldDefinition::query()
            ->where('company_id', $companyId)
            ->where('entity', $this->customFieldEntity())
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * Perusahaan aktif untuk memilih definisi. Hanya request tulis yang butuh definisi: request baca
     * (index/show/export) tidak boleh gagal di sini karena filter `company_id` lintas perusahaan (403
     * dari resolver), karena itu kontrak baca yang sudah ada. Penulisan tetap dijaga controller
     * (`activeCompanyId`) dan locator di `PersistsCustomFieldValues`.
     */
    private function customFieldCompanyId(): ?int
    {
        if ($this->isMethodSafe()) {
            return null;
        }

        $resolved = app(CompanyScopeResolver::class)->resolve($this, includeQuery: false);

        return $resolved !== null ? (int) $resolved : null;
    }

    /**
     * @return list<mixed>
     */
    private function customFieldRuleFor(CustomFieldDefinition $definition): array
    {
        $validation = is_array($definition->validation) ? $definition->validation : [];
        $rules = [$definition->required ? 'required' : 'nullable'];

        switch ($definition->type) {
            case CustomFieldDefinition::TYPE_TEXT:
                $this->appendTextRules($rules, $validation);
                break;
            case CustomFieldDefinition::TYPE_NUMBER:
                $this->appendNumericRules($rules, $validation, 'integer');
                break;
            case CustomFieldDefinition::TYPE_DECIMAL:
                $this->appendNumericRules($rules, $validation, 'numeric');
                break;
            case CustomFieldDefinition::TYPE_DATE:
                $this->appendDateRules($rules, $validation);
                break;
            case CustomFieldDefinition::TYPE_BOOLEAN:
                $rules[] = 'boolean';
                break;
            case CustomFieldDefinition::TYPE_SELECT:
                $rules[] = Rule::in($this->optionValues($definition));
                break;
            case CustomFieldDefinition::TYPE_RELATION:
                $rules[] = 'integer';
                break;
            default:
                $rules[] = 'prohibited';
        }

        return $rules;
    }

    /**
     * @param  list<mixed>  $rules
     * @param  array<string, mixed>  $validation
     */
    private function appendTextRules(array &$rules, array $validation): void
    {
        $rules[] = 'string';

        if (isset($validation['min_length']) && is_numeric($validation['min_length'])) {
            $rules[] = 'min:' . (int) $validation['min_length'];
        }

        if (isset($validation['max_length']) && is_numeric($validation['max_length'])) {
            $rules[] = 'max:' . (int) $validation['max_length'];
        }
    }

    /**
     * @param  list<mixed>  $rules
     * @param  array<string, mixed>  $validation
     */
    private function appendNumericRules(array &$rules, array $validation, string $base): void
    {
        $rules[] = $base;

        if (isset($validation['min']) && is_numeric($validation['min'])) {
            $rules[] = 'min:' . $validation['min'];
        }

        if (isset($validation['max']) && is_numeric($validation['max'])) {
            $rules[] = 'max:' . $validation['max'];
        }
    }

    /**
     * @param  list<mixed>  $rules
     * @param  array<string, mixed>  $validation
     */
    private function appendDateRules(array &$rules, array $validation): void
    {
        $rules[] = 'date_format:Y-m-d';

        if (isset($validation['min_date']) && is_string($validation['min_date'])) {
            $rules[] = 'after_or_equal:' . $validation['min_date'];
        }

        if (isset($validation['max_date']) && is_string($validation['max_date'])) {
            $rules[] = 'before_or_equal:' . $validation['max_date'];
        }
    }

    /**
     * @return list<string>
     */
    private function optionValues(CustomFieldDefinition $definition): array
    {
        $values = is_array($definition->options['values'] ?? null) ? $definition->options['values'] : [];

        return array_values(array_map(static fn (mixed $value): string => (string) $value, $values));
    }
}
