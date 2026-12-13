<?php

namespace App\Http\Controllers\ShiftScheduling;

use App\Actions\ShiftScheduling\DecideShiftSwapAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\ShiftScheduling\StoreShiftSwapRequest;
use App\Models\ShiftSwapRequest;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pengajuan tukar shift (T6D-PR5, #1395). Permission: shift_schedule.swap.*.
 * Keputusan approve/reject memakai SoD di {@see DecideShiftSwapAction}.
 */
class ShiftSwapRequestController extends Controller
{
    use ResolvesCompanyScope;

    public function __construct(private readonly DecideShiftSwapAction $decide) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $status = $request->query('status');

        $items = ShiftSwapRequest::query()
            ->with(['requester:id,name', 'target:id,name'])
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->when(is_string($status) && $status !== '', fn ($query) => $query->where('status', $status))
            ->orderByDesc('work_date')
            ->paginate($perPage);

        return response()->json($items);
    }

    public function show(ShiftSwapRequest $shiftSwapRequest): JsonResponse
    {
        return response()->json(['data' => $shiftSwapRequest->load(['requester:id,name', 'target:id,name'])]);
    }

    public function store(StoreShiftSwapRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $swap = ShiftSwapRequest::query()->create([
            ...$validated,
            'company_id' => $this->activeCompanyId($request),
            'status' => ShiftSwapRequest::STATUS_PENDING,
        ]);

        return response()->json(['data' => $swap], 201);
    }

    public function approve(Request $request, ShiftSwapRequest $shiftSwapRequest): JsonResponse
    {
        $this->assertPending($shiftSwapRequest);

        return response()->json([
            'data' => $this->decide->approve($shiftSwapRequest, $request->user()),
        ]);
    }

    public function reject(Request $request, ShiftSwapRequest $shiftSwapRequest): JsonResponse
    {
        $this->assertPending($shiftSwapRequest);

        return response()->json([
            'data' => $this->decide->reject($shiftSwapRequest, $request->user()),
        ]);
    }

    public function destroy(ShiftSwapRequest $shiftSwapRequest): JsonResponse
    {
        if ($shiftSwapRequest->status !== ShiftSwapRequest::STATUS_PENDING) {
            throw ApiErrorException::translated(422, 'shift_scheduling.swap_not_pending', 'shift_scheduling.swap_not_pending');
        }

        return $this->destroyModel($shiftSwapRequest);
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

    /**
     * Pengajuan milik perusahaan lain disembunyikan (404), bukan 403.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }
}
