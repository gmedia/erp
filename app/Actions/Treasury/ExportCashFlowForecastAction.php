<?php

namespace App\Actions\Treasury;

use App\Actions\Reports\ExportCashFlowReportAction;
use App\Exports\CashFlowForecastExport;
use App\Services\Treasury\CashFlowForecastService;
use App\Support\ExportStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel as ExcelFormat;

/**
 * Ekspor proyeksi arus kas ke XLSX/CSV (pola {@see ExportCashFlowReportAction}).
 * Penulis CSV diteruskan ke {@see ExportStorage::store()} agar netralisasi formula-injection aktif.
 */
class ExportCashFlowForecastAction
{
    public function __construct(
        private readonly CashFlowForecastService $forecastService,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function execute(array $filters): JsonResponse
    {
        $isCsv = ($filters['format'] ?? 'xlsx') === 'csv';
        $extension = $isCsv ? 'csv' : 'xlsx';
        $writerType = $isCsv ? ExcelFormat::CSV : ExcelFormat::XLSX;

        $filename = 'cash_flow_forecast_' . now()->format('Y-m-d_H-i-s') . '_' . Str::ulid() . '.' . $extension;
        $path = 'exports/' . $filename;

        ExportStorage::store(
            new CashFlowForecastExport($this->forecastService->forecast($filters)),
            $path,
            $writerType,
        );

        return response()->json(['url' => ExportStorage::url($path), 'filename' => $filename]);
    }
}
