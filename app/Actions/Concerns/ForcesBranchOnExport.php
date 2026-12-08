<?php

namespace App\Actions\Concerns;

use App\Support\ExportStorage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;

/**
 * Export yang dibatasi cabang. Cabang paksa (dari resolver) menimpa branch_id request
 * sehingga filter request tidak bisa dipakai untuk membocorkan cabang lain.
 *
 * Dipakai bersama ConfiguredXlsxExportAction / ConfiguredTransactionExportAction.
 */
trait ForcesBranchOnExport
{
    /**
     * @param  array<string, mixed>  $scopeFilters  Filter dari server (mis. company_id aktif); menimpa input request.
     */
    public function executeForBranch(FormRequest $request, ?int $forcedBranchId, array $scopeFilters = []): JsonResponse
    {
        $filters = [...$this->buildFilters($request->validated()), ...$scopeFilters];

        if ($forcedBranchId !== null) {
            $filters['branch_id'] = $forcedBranchId;
        }

        $filename = $this->exportFilename();
        $filePath = 'exports/' . $filename;

        ExportStorage::store($this->makeExport($filters), $filePath);

        return response()->json([
            'url' => ExportStorage::url($filePath),
            'filename' => $filename,
        ]);
    }

    abstract protected function exportFilename(): string;
}
