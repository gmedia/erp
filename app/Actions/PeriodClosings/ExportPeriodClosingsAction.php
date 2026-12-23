<?php

namespace App\Actions\PeriodClosings;

use App\Actions\Concerns\ConfiguredTransactionExportAction;
use App\Exports\PeriodClosingExport;

class ExportPeriodClosingsAction extends ConfiguredTransactionExportAction
{
    /**
     * @return array<string, mixed>
     */
    protected function filterDefaults(): array
    {
        return [
            'search' => null,
            'status' => null,
            'closing_type' => null,
            'fiscal_year_id' => null,
            'period_month' => null,
            'period_year' => null,
            'sort_by' => 'period_year',
            'sort_direction' => 'desc',
        ];
    }

    protected function filenamePrefix(): string
    {
        return 'period_closings';
    }

    protected function makeExport(array $filters): object
    {
        return new PeriodClosingExport($filters);
    }
}
