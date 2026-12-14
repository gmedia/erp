<?php

namespace App\Http\Controllers\ShiftScheduling;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\ShiftScheduling\StoreShiftPatternRequest;
use App\Http\Requests\ShiftScheduling\UpdateShiftPatternRequest;
use App\Models\ShiftPattern;
use App\Models\ShiftRotation;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD pola rotasi shift (T6D-PR5, #1395). Permission: shift_schedule.pattern.*.
 */
class ShiftPatternController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $branchId = $this->resolveBranchFromRequest($request);

        $items = ShiftPattern::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            // Pola perusahaan-wide (branch_id null) tetap tampil; pola cabang hanya milik cabang scope.
            ->when($branchId !== null, fn ($query) => $query->where(
                fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId),
            ))
            ->orderBy('name')
            ->paginate($perPage);

        return response()->json($items);
    }

    public function show(ShiftPattern $shiftPattern): JsonResponse
    {
        $this->abortUnlessPatternInScope($shiftPattern);

        return response()->json(['data' => $shiftPattern]);
    }

    public function store(StoreShiftPatternRequest $request): JsonResponse
    {
        $validated = $request->validated();
        // Operator ber-cabang hanya bisa membuat pola di cabangnya sendiri.
        $this->enforceBranchOnStore($validated);
        $companyId = $this->activeCompanyId($request);

        $pattern = ShiftPattern::query()->create([
            'company_id' => $companyId,
            'branch_id' => $validated['branch_id'] ?? null,
            'name' => $validated['name'],
            'cycle_days' => $validated['cycle_days'],
            'pattern' => $validated['pattern'],
            'is_active' => $validated['is_active'] ?? true,
        ]);

        return response()->json(['data' => $pattern], 201);
    }

    public function update(UpdateShiftPatternRequest $request, ShiftPattern $shiftPattern): JsonResponse
    {
        $this->abortUnlessPatternInScope($shiftPattern);

        $validated = array_filter(
            $request->validated(),
            fn ($value) => $value !== null,
        );
        // Operator ber-cabang tidak boleh memindahkan pola keluar dari cabangnya.
        $this->stripBranchIfScoped($validated);

        $shiftPattern->update($validated);

        return response()->json(['data' => $shiftPattern->refresh()]);
    }

    public function destroy(ShiftPattern $shiftPattern): JsonResponse
    {
        $this->abortUnlessPatternInScope($shiftPattern);

        // FK shift_rotations.shift_pattern_id = restrictOnDelete: pola yang sudah ditugaskan tidak boleh hilang.
        $inUse = ShiftRotation::query()->where('shift_pattern_id', $shiftPattern->id)->exists();

        if ($inUse) {
            throw ApiErrorException::translated(422, 'shift_scheduling.pattern_in_use', 'shift_scheduling.pattern_in_use');
        }

        return $this->destroyModel($shiftPattern);
    }

    /**
     * Pola/rotasi milik perusahaan lain disembunyikan (404), bukan 403, agar keberadaannya tidak bocor.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Pola milik cabang dibatasi ke cabang scope; pola perusahaan-wide (branch_id null) tetap terlihat
     * di seluruh cabang perusahaannya. Batas perusahaan ditegakkan oleh CompanyQueryScope pada query.
     */
    private function abortUnlessPatternInScope(ShiftPattern $shiftPattern): void
    {
        if ($shiftPattern->branch_id === null) {
            return;
        }

        $this->abortUnlessBranchInScope($shiftPattern->branch_id);
    }
}
