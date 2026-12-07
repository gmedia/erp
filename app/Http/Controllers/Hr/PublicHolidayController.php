<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Hr\StorePublicHolidayRequest;
use App\Http\Requests\Hr\UpdatePublicHolidayRequest;
use App\Http\Resources\Hr\PublicHolidayResource;
use App\Models\PublicHoliday;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicHolidayController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;

    public function index(Request $request): JsonResponse
    {
        $allowedBranchId = $this->resolveBranchScope(null);
        $year = is_numeric($request->query('year')) ? (int) $request->query('year') : null;
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $query = PublicHoliday::query()->with('branch')
            ->when($year !== null, fn ($q) => $q->whereYear('holiday_date', $year))
            ->when($allowedBranchId !== null, function ($q) use ($allowedBranchId) {
                // Cabang sendiri + libur nasional (branch_id null) yang berlaku untuk semua cabang.
                $q->where(fn ($inner) => $inner->whereNull('branch_id')->orWhere('branch_id', $allowedBranchId));
            })
            ->orderBy('holiday_date');

        return PublicHolidayResource::collection($query->paginate($perPage))->response();
    }

    public function show(PublicHoliday $publicHoliday): JsonResponse
    {
        $this->abortUnlessHolidayVisible($publicHoliday);

        return (new PublicHolidayResource($publicHoliday->load('branch')))->response();
    }

    public function store(StorePublicHolidayRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $this->ensureTargetBranchAllowed($validated['branch_id'] ?? null, $this->resolveBranchScope(null));

        $holiday = PublicHoliday::query()->create($validated);

        return response()->json([
            'message' => __('hr.public_holiday_created'),
            'data' => new PublicHolidayResource($holiday->load('branch')),
        ], 201);
    }

    public function update(UpdatePublicHolidayRequest $request, PublicHoliday $publicHoliday): JsonResponse
    {
        $allowedBranchId = $this->resolveBranchScope(null);
        $this->abortUnlessHolidayWritable($publicHoliday, $allowedBranchId);

        $validated = $request->validated();
        if (array_key_exists('branch_id', $validated)) {
            $this->ensureTargetBranchAllowed($validated['branch_id'], $allowedBranchId);
        }

        $publicHoliday->update($validated);

        return response()->json([
            'message' => __('hr.public_holiday_updated'),
            'data' => new PublicHolidayResource($publicHoliday->refresh()->load('branch')),
        ]);
    }

    public function destroy(PublicHoliday $publicHoliday): JsonResponse
    {
        $this->abortUnlessHolidayWritable($publicHoliday, $this->resolveBranchScope(null));

        $publicHoliday->delete();

        return response()->json(['message' => __('hr.public_holiday_deleted')]);
    }

    /**
     * Libur nasional (branch_id null) terlihat oleh semua cabang; libur cabang hanya oleh cabangnya.
     */
    private function abortUnlessHolidayVisible(PublicHoliday $publicHoliday): void
    {
        if ($publicHoliday->branch_id === null) {
            return;
        }

        $this->ensureRecordInAllowedBranch($publicHoliday->branch_id, $this->resolveBranchScope(null));
    }

    /**
     * Ubah/hapus libur nasional hanya untuk pengguna tanpa batasan cabang (view_all_branches).
     */
    private function abortUnlessHolidayWritable(PublicHoliday $publicHoliday, ?int $allowedBranchId): void
    {
        if ($publicHoliday->branch_id === null) {
            if ($allowedBranchId !== null) {
                abort(404);
            }

            return;
        }

        $this->ensureRecordInAllowedBranch($publicHoliday->branch_id, $allowedBranchId);
    }
}
