<?php

namespace App\Http\Requests\Reports;

class ExportDemandForecastReportRequest extends AbstractDemandForecastReportRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return array_merge(
            $this->demandForecastRules(),
            $this->exportFormatRules(),
        );
    }
}
