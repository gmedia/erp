<?php

namespace App\Http\Requests\Analytics;

use App\Http\Requests\AuthorizedFormRequest;
use App\Services\Analytics\PivotAnalyticsService;
use Illuminate\Validation\Rule;

/**
 * Validasi query Pivot BI deterministik (#2308).
 */
class PivotAnalyticsRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $dataset = $this->input('dataset');
        $dimensions = is_string($dataset) ? PivotAnalyticsService::dimensionsFor($dataset) : [];

        return [
            'dataset' => ['required', 'string', Rule::in(PivotAnalyticsService::datasetKeys())],
            'row_dim' => ['required', 'string', Rule::in($dimensions)],
            'col_dim' => ['required', 'string', Rule::in($dimensions)],
            'metric' => ['required', 'string', Rule::in(PivotAnalyticsService::metricKeys())],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'branch_id' => ['nullable', 'integer'],
        ];
    }
}
