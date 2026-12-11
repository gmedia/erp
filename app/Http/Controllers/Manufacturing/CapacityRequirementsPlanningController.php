<?php

namespace App\Http\Controllers\Manufacturing;

use App\Actions\Manufacturing\ComputeWorkCenterCapacityAction;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Manufacturing\CapacityRequirementsPlanningRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Laporan Capacity Requirements Planning (Track 6B, T6B-PR2, #1333).
 *
 * Data dibatasi perusahaan aktif + cabang pengguna. Filter `branch_id`/`work_center_id` di luar cakupan
 * menghasilkan ringkasan kosong seragam (200), bukan 403/422 yang membocorkan keberadaan record.
 */
class CapacityRequirementsPlanningController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request, ComputeWorkCenterCapacityAction $action): JsonResponse
    {
        $query = CapacityRequirementsPlanningRequest::validate($request);
        $companyId = $this->activeCompanyId($request);

        // Pengguna ber-cabang selalu dibatasi ke cabangnya; admin boleh memilih cabang dalam perusahaannya.
        $branchId = $this->resolveBranchScope(null) ?? $this->intOrNull($query['branch_id'] ?? null);
        $workCenterId = $this->intOrNull($query['work_center_id'] ?? null);

        $result = $action->execute(
            $companyId,
            $branchId,
            $workCenterId,
            (string) $query['start_date'],
            (string) $query['end_date'],
        );

        return response()->json(['data' => $result]);
    }

    /**
     * Sembunyikan keberadaan record perusahaan lain (404) alih-alih 403 (anti-oracle lintas perusahaan).
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_scalar($value) && ! is_bool($value) && is_numeric($value) ? (int) $value : null;
    }
}
