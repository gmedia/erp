<?php

namespace App\Http\Requests\Pivot;

use App\Domain\Company\CompanyScopeResolver;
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
            'config' => ['required', 'array'],
            'config.rows' => ['nullable', 'array', 'max:' . PivotDatasetRegistry::MAX_ROW_DIMENSIONS],
            'config.rows.*' => ['string', 'max:60'],
            'config.columns' => ['nullable', 'array', 'max:' . PivotDatasetRegistry::MAX_COLUMN_DIMENSIONS],
            'config.columns.*' => ['string', 'max:60'],
            'config.metrics' => ['required', 'array', 'min:1', 'max:' . PivotDatasetRegistry::MAX_METRICS],
            'config.metrics.*' => ['string', 'max:60'],
            'config.filters' => ['nullable', 'array', 'max:' . PivotDatasetRegistry::MAX_FILTERS],
            'config.filters.*.dimension' => ['required', 'string', 'max:60'],
            'config.filters.*.value' => ['required', 'max:120'],
            'is_shared' => ['nullable', 'boolean'],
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
            static function (Validator $validator): void {
                // Input tak valid di rules() sudah 422; validasi kunci hanya bila dataset dan config valid.
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $dataset = (string) $validator->getData()['dataset'];
                $config = (array) $validator->getData()['config'];
                $definition = PivotDatasetRegistry::definition($dataset);

                $dimensions = array_merge($config['rows'] ?? [], $config['columns'] ?? []);
                $metrics = $config['metrics'] ?? [];
                $filterDims = array_map(static fn (array $f): string => (string) ($f['dimension'] ?? ''), $config['filters'] ?? []);

                $unknown = [
                    ...array_diff($dimensions, array_keys($definition['dimensions'])),
                    ...array_diff($metrics, array_keys($definition['metrics'])),
                    ...array_diff($filterDims, array_keys($definition['dimensions'])),
                ];

                if ($unknown !== []) {
                    $validator->errors()->add('dataset', __('pivot_bi.invalid_definition'));
                }
            },
        ];
    }
}
