<?php

namespace App\Http\Requests\Pivot;

use App\Support\Pivot\PivotDatasetRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Validasi eksekusi pivot ad-hoc (T6A-PR8, #1420). Semua identifier berupa kunci whitelist registri;
 * tidak ada nama tabel/kolom bebas. Validasi kunci terhadap dataset dilakukan di hook after().
 */
class RunPivotReportRequest extends FormRequest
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
        return [
            'dataset' => ['required', 'string', 'in:' . implode(',', PivotDatasetRegistry::keys())],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'rows' => ['nullable', 'array', 'max:' . PivotDatasetRegistry::MAX_ROW_DIMENSIONS],
            'rows.*' => ['string', 'max:60'],
            'columns' => ['nullable', 'array', 'max:' . PivotDatasetRegistry::MAX_COLUMN_DIMENSIONS],
            'columns.*' => ['string', 'max:60'],
            'metrics' => ['required', 'array', 'min:1', 'max:' . PivotDatasetRegistry::MAX_METRICS],
            'metrics.*' => ['string', 'max:60'],
            'filters' => ['nullable', 'array', 'max:' . PivotDatasetRegistry::MAX_FILTERS],
            'filters.*.dimension' => ['required', 'string', 'max:60'],
            'filters.*.value' => ['required', 'max:120'],
        ];
    }

    /**
     * Setiap dimensi/metrik/filter wajib terdaftar di dataset terpilih; selain itu 422 seragam.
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

                $dataset = (string) $this->input('dataset');
                $definition = PivotDatasetRegistry::definition($dataset);

                $dimensions = [...(array) $this->input('rows', []), ...(array) $this->input('columns', [])];
                $metrics = (array) $this->input('metrics', []);
                $filterDims = array_map(
                    static fn (mixed $filter): string => is_array($filter) ? (string) ($filter['dimension'] ?? '') : '',
                    (array) $this->input('filters', []),
                );

                $unknown = [
                    ...array_diff($dimensions, array_keys($definition['dimensions'])),
                    ...array_diff($metrics, array_keys($definition['metrics'])),
                    ...array_diff($filterDims, array_keys($definition['dimensions'])),
                ];

                // Satu pesan seragam untuk semua kunci tak dikenal: tidak membedakan dimensi/metrik/filter.
                if ($unknown !== []) {
                    $validator->errors()->add('dataset', __('pivot_bi.invalid_definition'));
                }
            },
        ];
    }
}
