<?php

namespace App\Http\Requests\Pivot;

use App\Domain\Company\CompanyScopeResolver;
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
            'config' => ['sometimes', 'array'],
            'config.rows' => ['nullable', 'array', 'max:' . PivotDatasetRegistry::MAX_ROW_DIMENSIONS],
            'config.rows.*' => ['string', 'max:60'],
            'config.columns' => ['nullable', 'array', 'max:' . PivotDatasetRegistry::MAX_COLUMN_DIMENSIONS],
            'config.columns.*' => ['string', 'max:60'],
            'config.metrics' => ['sometimes', 'array', 'min:1', 'max:' . PivotDatasetRegistry::MAX_METRICS],
            'config.metrics.*' => ['string', 'max:60'],
            'config.filters' => ['nullable', 'array', 'max:' . PivotDatasetRegistry::MAX_FILTERS],
            'config.filters.*.dimension' => ['required', 'string', 'max:60'],
            'config.filters.*.value' => ['required', 'max:120'],
            'is_shared' => ['sometimes', 'boolean'],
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

                $definitionSpec = PivotDatasetRegistry::definition($definition->dataset);
                $dimensions = array_merge($config['rows'] ?? [], $config['columns'] ?? []);
                $metrics = $config['metrics'] ?? [];
                $filterDims = array_map(static fn (array $f): string => (string) ($f['dimension'] ?? ''), $config['filters'] ?? []);

                $unknown = [
                    ...array_diff($dimensions, array_keys($definitionSpec['dimensions'])),
                    ...array_diff($metrics, array_keys($definitionSpec['metrics'])),
                    ...array_diff($filterDims, array_keys($definitionSpec['dimensions'])),
                ];

                if ($unknown !== []) {
                    $validator->errors()->add('dataset', __('pivot_bi.invalid_definition'));
                }
            },
        ];
    }
}
