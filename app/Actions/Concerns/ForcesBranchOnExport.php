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
    public function executeForBranch(FormRequest $request, ?int $forcedBranchId): JsonResponse
    {
        $filters = $this->buildFilters($request->validated());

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
