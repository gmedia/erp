<?php

namespace App\Http\Requests\Pivot\Concerns;

use App\Support\Pivot\PivotDatasetRegistry;
use Illuminate\Validation\Validator;

/**
 * Aturan config pivot bersama untuk Store/Update (T6A-PR8, #1420). Dimensi, metrik, dan filter
 * hanya boleh kunci whitelist dataset; tidak ada identifier SQL dari input.
 */
trait ValidatesPivotDefinitionConfig
{
    /**
     * @param  bool  $required  true untuk store (config & metrics wajib), false untuk update (sometimes)
     * @return array<string, array<int, mixed>>
     */
    protected function pivotConfigRules(bool $required): array
    {
        $prefix = $required ? 'required' : 'sometimes';

        return [
            'config' => [$prefix, 'array'],
            'config.rows' => ['nullable', 'array', 'max:' . PivotDatasetRegistry::MAX_ROW_DIMENSIONS],
            'config.rows.*' => ['string', 'max:60'],
            'config.columns' => ['nullable', 'array', 'max:' . PivotDatasetRegistry::MAX_COLUMN_DIMENSIONS],
            'config.columns.*' => ['string', 'max:60'],
            'config.metrics' => [$prefix, 'array', 'min:1', 'max:' . PivotDatasetRegistry::MAX_METRICS],
            'config.metrics.*' => ['string', 'max:60'],
            'config.filters' => ['nullable', 'array', 'max:' . PivotDatasetRegistry::MAX_FILTERS],
            'config.filters.*.dimension' => ['required', 'string', 'max:60'],
            'config.filters.*.value' => ['required', 'max:120'],
            'is_shared' => [$required ? 'nullable' : 'sometimes', 'boolean'],
        ];
    }

    /**
     * Menolak kunci dimensi/metrik/filter yang tidak ada di definisi dataset (422 seragam).
     *
     * @param  array{dimensions: array<string, mixed>, metrics: array<string, mixed>}  $definition
     * @param  array<string, mixed>  $config
     */
    protected function addUnknownPivotKeyErrors(Validator $validator, array $definition, array $config): void
    {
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
    }
}
