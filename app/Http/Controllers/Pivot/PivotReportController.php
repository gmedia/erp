<?php

namespace App\Http\Controllers\Pivot;

use App\Actions\Pivot\BuildPivotReportAction;
use App\Exports\PivotReportExport;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pivot\RunPivotReportRequest;
use App\Support\ExportStorage;
use App\Support\Pivot\PivotDatasetRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel as ExcelFormat;

/**
 * Eksekusi pivot ad-hoc dan katalog dataset whitelist (T6A-PR8, #1420).
 *
 * Perusahaan aktif selalu dari resolver (bukan payload). Cabang mengikuti kebijakan
 * ResolvesBranchScope (user cabang tunggal dipaksa ke cabangnya), sehingga payload tidak bisa
 * melintasi cabang maupun perusahaan.
 */
class PivotReportController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function datasets(): JsonResponse
    {
        $data = [];

        foreach (PivotDatasetRegistry::keys() as $key) {
            $definition = PivotDatasetRegistry::definition($key);

            $data[] = [
                'key' => $key,
                'label' => $definition['label'],
                'dimensions' => $this->catalogEntries($definition['dimensions']),
                'metrics' => $this->catalogEntries($definition['metrics']),
            ];
        }

        return response()->json(['data' => $data]);
    }

    public function run(RunPivotReportRequest $request, BuildPivotReportAction $action): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);
        $branchIds = $branchId !== null ? [$branchId] : null;

        $result = $action->execute($request->validated(), $companyId, $branchIds);

        return response()->json(['data' => $result]);
    }

    /**
     * Ekspor Excel dari hasil pivot yang sama dengan {@see run()} (batas sel dan izin identik).
     * Respons `{url, filename}` mengikuti kontrak ekspor laporan lain (useExport).
     */
    public function export(RunPivotReportRequest $request, BuildPivotReportAction $action): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);
        $branchIds = $branchId !== null ? [$branchId] : null;

        $validated = $request->validated();
        $result = $action->execute($validated, $companyId, $branchIds);

        $definition = PivotDatasetRegistry::definition($validated['dataset']);
        $metricKeys = $validated['metrics'];
        $metricLabels = array_map(
            static fn (string $key): string => $definition['metrics'][$key]['label'],
            $metricKeys,
        );
        $rowsHeading = implode(' / ', array_map(
            static fn (string $key): string => $definition['dimensions'][$key]['label'],
            $validated['rows'] ?? [],
        )) ?: 'Total';

        $filename = 'pivot_report_' . now()->format('Y-m-d_H-i-s') . '_' . Str::ulid() . '.xlsx';
        $filePath = 'exports/' . $filename;

        ExportStorage::store(
            new PivotReportExport($result, $metricKeys, $metricLabels, $rowsHeading),
            $filePath,
            ExcelFormat::XLSX,
        );

        return response()->json([
            'url' => ExportStorage::url($filePath),
            'filename' => $filename,
        ]);
    }

    /**
     * @param  array<string, array{label: string, type?: string}>  $entries
     * @return list<array{key: string, label: string, type?: string}>
     */
    private function catalogEntries(array $entries): array
    {
        $rows = [];

        foreach ($entries as $key => $entry) {
            $row = ['key' => (string) $key, 'label' => $entry['label']];

            if (isset($entry['type'])) {
                $row['type'] = $entry['type'];
            }

            $rows[] = $row;
        }

        return $rows;
    }
}
