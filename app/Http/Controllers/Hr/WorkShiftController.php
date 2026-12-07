<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Http\Requests\Hr\StoreWorkShiftRequest;
use App\Http\Requests\Hr\UpdateWorkShiftRequest;
use App\Http\Resources\Hr\WorkShiftResource;
use App\Models\WorkShift;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WorkShiftController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $search = $request->query('search');
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $shifts = WorkShift::query()
            ->when(is_string($search) && $search !== '', function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('code', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%");
                });
            })
            ->orderBy('code')
            ->paginate($perPage);

        return WorkShiftResource::collection($shifts)->response();
    }

    public function show(WorkShift $workShift): JsonResponse
    {
        return (new WorkShiftResource($workShift))->response();
    }

    public function store(StoreWorkShiftRequest $request): JsonResponse
    {
        $shift = WorkShift::query()->create($this->payload($request->validated()));

        return response()->json([
            'message' => __('hr.work_shift_created'),
            'data' => new WorkShiftResource($shift),
        ], 201);
    }

    public function update(UpdateWorkShiftRequest $request, WorkShift $workShift): JsonResponse
    {
        $workShift->update($this->payload($request->validated()));

        return response()->json([
            'message' => __('hr.work_shift_updated'),
            'data' => new WorkShiftResource($workShift->refresh()),
        ]);
    }

    public function destroy(WorkShift $workShift): JsonResponse
    {
        $workShift->delete();

        return response()->json(['message' => __('hr.work_shift_deleted')]);
    }

    /**
     * Membuang nilai null agar default kolom DB berlaku, lalu menurunkan
     * is_overnight dari jam bila klien tidak mengirimnya (start > end = melewati tengah malam).
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function payload(array $validated): array
    {
        $payload = array_filter($validated, fn ($value) => $value !== null);

        if (! array_key_exists('is_overnight', $payload)
            && isset($payload['start_time'], $payload['end_time'])) {
            $payload['is_overnight'] = $payload['start_time'] > $payload['end_time'];
        }

        return $payload;
    }
}
