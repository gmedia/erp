<?php

namespace App\Http\Controllers\ShiftScheduling;

use App\Actions\ShiftScheduling\DecideShiftSwapAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\ShiftScheduling\StoreShiftSwapRequest;
use App\Models\ShiftSwapRequest;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pengajuan tukar shift (T6D-PR5, #1395). Permission: shift_schedule.swap.*.
 * Keputusan approve/reject memakai SoD di {@see DecideShiftSwapAction}.
 */
class ShiftSwapRequestController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function __construct(private readonly DecideShiftSwapAction $decide) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $status = $request->query('status');
        $branchId = $this->resolveBranchFromRequest($request);

        $items = ShiftSwapRequest::query()
            ->with(['requester:id,name', 'target:id,name'])
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->when($branchId !== null, fn ($query) => $query->where(
                fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId),
            ))
            ->when(is_string($status) && $status !== '', fn ($query) => $query->where('status', $status))
            ->orderByDesc('work_date')
            ->paginate($perPage);

        return response()->json($items);
    }

    public function show(ShiftSwapRequest $shiftSwapRequest): JsonResponse
    {
        $this->abortUnlessSwapInScope($shiftSwapRequest);

        return response()->json(['data' => $shiftSwapRequest->load(['requester:id,name', 'target:id,name'])]);
    }

    public function store(StoreShiftSwapRequest $request): JsonResponse
    {
        $validated = $request->validated();
        // Cabang pemohon dipaksa ke cabang scope (operator cabang tidak bisa mengajukan di cabang lain).
        $this->enforceBranchOnStore($validated);
        $companyId = $this->activeCompanyId($request);

        // Pre-check: hanya pengajuan pending yang memblokir (rejected/cancelled boleh diajukan ulang).
        $duplicate = ShiftSwapRequest::query()
            ->where('company_id', $companyId)
            ->where('requester_employee_id', $validated['requester_employee_id'])
            ->whereDate('work_date', $validated['work_date'])
            ->where('status', ShiftSwapRequest::STATUS_PENDING)
            ->exists();

        if ($duplicate) {
            throw $this->duplicateSwap();
        }

        try {
            $swap = ShiftSwapRequest::query()->create([
                ...$validated,
                'company_id' => $companyId,
                'status' => ShiftSwapRequest::STATUS_PENDING,
            ]);
        } catch (QueryException $exception) {
            // Dua permintaan lolos pre-check bersamaan: unique index pending menolak -> 422 seragam, bukan 500.
            if ($this->isDuplicateKey($exception)) {
                throw $this->duplicateSwap();
            }

            throw $exception;
        }

        return response()->json(['data' => $swap], 201);
    }

    public function approve(Request $request, ShiftSwapRequest $shiftSwapRequest): JsonResponse
    {
        $this->abortUnlessSwapInScope($shiftSwapRequest);
        $this->assertPending($shiftSwapRequest);

        return response()->json([
            'data' => $this->decide->approve($shiftSwapRequest, $request->user()),
        ]);
    }

    public function reject(Request $request, ShiftSwapRequest $shiftSwapRequest): JsonResponse
    {
        $this->abortUnlessSwapInScope($shiftSwapRequest);
        $this->assertPending($shiftSwapRequest);

        return response()->json([
            'data' => $this->decide->reject($shiftSwapRequest, $request->user()),
        ]);
    }

    public function destroy(ShiftSwapRequest $shiftSwapRequest): JsonResponse
    {
        $this->abortUnlessSwapInScope($shiftSwapRequest);
        $this->assertPending($shiftSwapRequest);

        // Pengajuan pending dihapus dengan jejak audit tetap: pakai status cancelled, bukan hard delete.
        $shiftSwapRequest->forceFill(['status' => ShiftSwapRequest::STATUS_CANCELLED])->save();

        return response()->json(null, 204);
    }

    /**
     * Pengajuan milik perusahaan lain disembunyikan (404), bukan 403.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Pengajuan tanpa cabang bersifat perusahaan-wide dan tetap terlihat di seluruh cabang perusahaannya.
     */
    private function abortUnlessSwapInScope(ShiftSwapRequest $swap): void
    {
        if ($swap->branch_id === null) {
            return;
        }

        $this->abortUnlessBranchInScope($swap->branch_id);
    }

    private function duplicateSwap(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'shift_scheduling.swap_duplicate_pending', 'shift_scheduling.swap_duplicate_pending');
    }

    private function isDuplicateKey(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23000'
            && (int) ($exception->errorInfo[1] ?? 0) === 1062;
    }

    /**
     * Pengajuan yang sudah diputuskan tidak boleh diubah lagi (status terminal immutable).
     */
    private function assertPending(ShiftSwapRequest $swap): void
    {
        if ($swap->status !== ShiftSwapRequest::STATUS_PENDING) {
            throw ApiErrorException::translated(422, 'shift_scheduling.swap_not_pending', 'shift_scheduling.swap_not_pending');
        }
    }
}
