<?php

namespace App\Http\Requests\Pivot;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\Pivot\Concerns\ValidatesPivotDefinitionConfig;
use App\Models\PivotReportDefinition;
use App\Support\Pivot\PivotDatasetRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi pembaruan definisi pivot (T6A-PR8, #1420). Dataset tidak dapat diubah setelah dibuat
 * (konfigurasi harus tetap konsisten dengan dataset). Nama unik per perusahaan, kecuali dirinya sendiri.
 */
class UpdatePivotReportDefinitionRequest extends FormRequest
{
    use ValidatesPivotDefinitionConfig;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        /** @var PivotReportDefinition|null $definition */
        $definition = $this->route('pivot_report_definition');
        $companyId = $definition !== null
            ? $definition->company_id
            : app(CompanyScopeResolver::class)->activeOrDefaultCompanyId();

        return [
            'name' => ['sometimes', 'string', 'max:120', Rule::unique('pivot_report_definitions', 'name')
                ->where('company_id', $companyId)
                ->ignore($definition?->getKey())],
            ...$this->pivotConfigRules(required: false),
        ];
    }

    /**
     * Validasi kunci terhadap dataset milik definisi (dataset tidak diubah).
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                /** @var PivotReportDefinition|null $definition */
                $definition = $this->route('pivot_report_definition');
                $config = $this->input('config');

                if ($definition === null || ! is_array($config)) {
                    return;
                }

                $this->addUnknownPivotKeyErrors($validator, PivotDatasetRegistry::definition($definition->dataset), $config);
            },
        ];
    }
}
