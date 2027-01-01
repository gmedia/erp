<?php

namespace App\Http\Requests\Reports;

class IndexDemandForecastReportRequest extends AbstractDemandForecastReportRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return array_merge(
            $this->demandForecastRules(),
            $this->indexPaginationRules(),
            [
                'page' => ['nullable', 'integer', 'min:1'],
            ],
        );
    }
}
