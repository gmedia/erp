<?php

namespace App\Actions\Treasury;

use App\Actions\Concerns\ExportsReportToExcel;
use App\Actions\Reports\ExportCashFlowReportAction;
use App\Exports\CashFlowForecastExport;
use App\Services\Treasury\CashFlowForecastService;

/**
 * Ekspor proyeksi arus kas ke Excel (pola {@see ExportCashFlowReportAction}).
 */
class ExportCashFlowForecastAction
{
    use ExportsReportToExcel;

    public function __construct(
        private readonly CashFlowForecastService $forecastService,
    ) {}

    protected function filenamePrefix(): string
    {
        return 'cash_flow_forecast';
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function makeExport(array $filters): object
    {
        return new CashFlowForecastExport($this->forecastService->forecast($filters));
    }
}
