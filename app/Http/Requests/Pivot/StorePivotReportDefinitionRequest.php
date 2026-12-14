<?php

namespace App\Http\Requests\Pivot;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\Pivot\Concerns\ValidatesPivotDefinitionConfig;
use App\Support\Pivot\PivotDatasetRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi pembuatan definisi pivot (T6A-PR8, #1420). Dataset, dimensi, dan metrik hanya kunci registri.
 * Nama unik per perusahaan aktif (tanpa `exists:` tak ter-skop).
 */
class StorePivotReportDefinitionRequest extends FormRequest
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
        $companyId = app(CompanyScopeResolver::class)->activeOrDefaultCompanyId();

        return [
            'name' => ['required', 'string', 'max:120', Rule::unique('pivot_report_definitions', 'name')->where('company_id', $companyId)],
            'dataset' => ['required', 'string', Rule::in(PivotDatasetRegistry::keys())],
            ...$this->pivotConfigRules(required: true),
        ];
    }

    /**
     * Setiap dimensi/metrik/filter wajib kunci whitelist dataset terpilih (422 seragam bila tidak).
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                // Input tak valid di rules() sudah 422; validasi kunci hanya bila dataset dan config valid.
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $this->addUnknownPivotKeyErrors(
                    $validator,
                    PivotDatasetRegistry::definition((string) $validator->getData()['dataset']),
                    (array) $validator->getData()['config'],
                );
            },
        ];
    }
}
