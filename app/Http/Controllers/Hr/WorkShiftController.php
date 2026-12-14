<?php

namespace App\Http\Controllers\Hr;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Hr\StoreWorkShiftRequest;
use App\Http\Requests\Hr\UpdateWorkShiftRequest;
use App\Http\Resources\Hr\WorkShiftResource;
use App\Models\AttendanceRecord;
use App\Models\OvertimeRule;
use App\Models\ShiftSwapRequest;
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
        $validated = $request->validated();

        // Jam berubah tanpa is_overnight eksplisit -> hitung ulang dari pasangan hasil merge (cegah state korup).
        if (! isset($validated['is_overnight'])
            && (array_key_exists('start_time', $validated) || array_key_exists('end_time', $validated))) {
            $start = $validated['start_time'] ?? substr((string) $workShift->start_time, 0, 5);
            $end = $validated['end_time'] ?? substr((string) $workShift->end_time, 0, 5);
            $validated['is_overnight'] = $start > $end;
        }

        $workShift->update($this->payload($validated));

        return response()->json([
            'message' => __('hr.work_shift_updated'),
            'data' => new WorkShiftResource($workShift->refresh()),
        ]);
    }

    public function destroy(WorkShift $workShift): JsonResponse
    {
        // FK attendance_records.work_shift_id = restrictOnDelete: shift yang sudah dipakai tidak boleh hilang diam-diam.
        // Penjadwalan shift (T6D-PR5) juga merujuk shift ini dengan FK RESTRICT: cek semuanya agar tidak 500.
        $inUse = AttendanceRecord::query()->where('work_shift_id', $workShift->id)->exists()
            || ShiftSwapRequest::query()
                ->where('requester_shift_id', $workShift->id)
                ->orWhere('target_shift_id', $workShift->id)
                ->exists()
            || OvertimeRule::query()->where('work_shift_id', $workShift->id)->exists();

        if ($inUse) {
            throw ApiErrorException::translated(422, 'hr.work_shift_in_use', 'hr.work_shift_in_use');
        }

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
