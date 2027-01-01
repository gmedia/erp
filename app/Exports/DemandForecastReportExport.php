<?php

namespace App\Exports;

use App\Actions\Reports\IndexDemandForecastReportAction;
use App\Exports\Concerns\AbstractReportIndexExport;
use App\Http\Requests\Reports\IndexDemandForecastReportRequest;
use App\Services\DataMigration\SpreadsheetArchiveGuard;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class DemandForecastReportExport extends AbstractReportIndexExport implements WithHeadings, WithMapping
{
    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return array_map(
            static fn (string $heading): string => SpreadsheetArchiveGuard::sanitizeCellString($heading),
            [
                'Product Code',
                'Product Name',
                'Category',
                'Warehouse Code',
                'Warehouse Name',
                'Branch',
                'Available Stock',
                'Reorder Point',
                'Avg Daily Demand',
                'Seasonal Index',
                'Forecast Demand',
                'Suggested Reorder Qty',
                'Confidence',
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<int, mixed>
     */
    public function map($row): array
    {
        return [
            $this->textCell(data_get($row, 'product.code')),
            $this->textCell(data_get($row, 'product.name')),
            $this->textCell(data_get($row, 'product.category.name')),
            $this->textCell(data_get($row, 'warehouse.code')),
            $this->textCell(data_get($row, 'warehouse.name')),
            $this->textCell(data_get($row, 'warehouse.branch.name')),
            $this->numericValue($row['available_stock'] ?? null) ?? 0,
            $this->numericValue($row['reorder_point'] ?? null) ?? 0,
            $this->numericValue($row['avg_daily_demand'] ?? null) ?? 0,
            $this->numericValue($row['seasonal_index'] ?? null) ?? 0,
            $this->numericValue($row['forecast_demand'] ?? null) ?? 0,
            $this->numericValue($row['suggested_reorder_qty'] ?? null) ?? 0,
            $this->textCell($row['confidence'] ?? null),
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function numericColumnHeadings(): array
    {
        return [
            'Available Stock',
            'Reorder Point',
            'Avg Daily Demand',
            'Seasonal Index',
            'Forecast Demand',
            'Suggested Reorder Qty',
        ];
    }

    protected function actionClass(): string
    {
        return IndexDemandForecastReportAction::class;
    }

    protected function requestClass(): string
    {
        return IndexDemandForecastReportRequest::class;
    }

    private function textCell(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        return SpreadsheetArchiveGuard::sanitizeCellString((string) $value);
    }
}
