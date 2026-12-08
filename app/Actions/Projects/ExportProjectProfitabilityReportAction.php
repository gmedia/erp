<?php

namespace App\Actions\Projects;

use App\Exports\ProjectProfitabilityExport;
use App\Support\ExportStorage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel as ExcelFormat;

/**
 * Ekspor laporan profitabilitas proyek ke xlsx/csv (T4C-PR6, #1120). Bentuk respons sama dengan ekspor
 * laporan lain (`url` + `filename`). Cakupan cabang ditentukan pemanggil dan tertanam di ekspor.
 */
class ExportProjectProfitabilityReportAction
{
    /**
     * @param  array<int, int>  $branchIds
     */
    public function execute(FormRequest $request, array $branchIds, ?int $companyId = null): JsonResponse
    {
        $filters = array_filter(
            $request->validated(),
            static fn (mixed $value): bool => $value !== null && $value !== '',
        );
        $isCsv = ($filters['format'] ?? 'xlsx') === 'csv';
        $extension = $isCsv ? 'csv' : 'xlsx';
        $filename = 'project_profitability_report_' . now()->format('Y-m-d_H-i-s') . '_' . Str::ulid() . '.' . $extension;
        $path = 'exports/' . $filename;

        ExportStorage::store(
            new ProjectProfitabilityExport($filters, $branchIds, $companyId),
            $path,
            $isCsv ? ExcelFormat::CSV : ExcelFormat::XLSX,
        );

        return response()->json([
            'url' => ExportStorage::url($path),
            'filename' => $filename,
        ]);
    }
}
