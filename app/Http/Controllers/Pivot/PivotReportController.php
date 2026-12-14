<?php

namespace App\Http\Controllers\Pivot;

use App\Actions\Pivot\BuildPivotReportAction;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pivot\RunPivotReportRequest;
use App\Support\Pivot\PivotDatasetRegistry;
use Illuminate\Http\JsonResponse;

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
