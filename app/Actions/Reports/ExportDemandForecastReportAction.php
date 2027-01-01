<?php

namespace App\Actions\Reports;

use App\Actions\Reports\Concerns\ConfiguredReportExportAction;
use App\Exports\DemandForecastReportExport;

class ExportDemandForecastReportAction extends ConfiguredReportExportAction
{
    protected function filenamePrefix(): string
    {
        return 'demand_forecast_report';
    }

    protected function makeExport(array $filters): object
    {
        return new DemandForecastReportExport($filters);
    }
}
