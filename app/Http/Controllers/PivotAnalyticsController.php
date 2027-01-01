<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Analytics\PivotAnalyticsRequest;
use App\Services\Analytics\PivotAnalyticsService;
use App\Services\DataMigration\SpreadsheetArchiveGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * Endpoint read-only Pivot BI deterministik (#2308).
 *
 * Izin memakai permission laporan existing `financial_dashboard`. Perusahaan aktif dan cabang
 * selalu di-resolve dari konteks request (tidak dari payload), sehingga data tidak dapat melintas
 * perusahaan atau cabang yang tidak diizinkan.
 */
class PivotAnalyticsController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function __construct(private readonly PivotAnalyticsService $service) {}

    public function index(PivotAnalyticsRequest $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);

        return response()->json([
            'data' => $this->service->execute($request->validated(), $companyId, $branchId),
        ]);
    }

    public function export(PivotAnalyticsRequest $request): Response
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);
        $result = $this->service->execute($request->validated(), $companyId, $branchId);

        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            throw new RuntimeException('Unable to open temporary CSV stream.');
        }

        $header = [SpreadsheetArchiveGuard::sanitizeCellString($result['row_dim'])];

        foreach ($result['columns'] as $column) {
            $header[] = SpreadsheetArchiveGuard::sanitizeCellString($column['label']);
        }

        $header[] = 'Total';
        fputcsv($handle, $header);

        foreach ($result['rows'] as $row) {
            $line = [SpreadsheetArchiveGuard::sanitizeCellString($row['label'])];

            foreach ($result['columns'] as $column) {
                $line[] = $result['matrix'][$row['key']][$column['key']] ?? $result['grand_total'];
            }

            $line[] = $result['row_totals'][$row['key']] ?? $result['grand_total'];
            fputcsv($handle, $line);
        }

        $totalLine = ['Total'];

        foreach ($result['columns'] as $column) {
            $totalLine[] = $result['col_totals'][$column['key']] ?? $result['grand_total'];
        }

        $totalLine[] = $result['grand_total'];
        fputcsv($handle, $totalLine);

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        $filename = 'pivot_analytics_' . now()->format('Y-m-d_H-i-s') . '.csv';

        return response($csv === false ? '' : $csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }
}
