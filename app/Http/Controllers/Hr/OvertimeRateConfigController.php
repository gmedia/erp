<?php

namespace App\Http\Controllers\Hr;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Hr\OvertimeRateConfigRequest;
use App\Models\OvertimeRateConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD tarif lembur PP 35/2021 (T3A-PR3b #1044). Permission: hr_overtime.
 */
class OvertimeRateConfigController extends Controller
{
    /**
     * Fields yang boleh diubah lewat PUT parsial. Nilai lama dipertahankan bila tidak dikirim.
     */
    private const UPDATABLE_FIELDS = [
        'day_type',
        'hour_tier_from',
        'hour_tier_to',
        'multiplier',
        'hourly_divisor',
        'effective_from',
        'effective_to',
        'is_active',
    ];

    public function index(Request $request): JsonResponse
    {
        $dayType = $request->query('day_type');
        $dayType = is_string($dayType) ? $dayType : null;

        $items = OvertimeRateConfig::query()
            ->when($dayType !== null, fn ($query) => $query->where('day_type', $dayType))
            ->orderBy('day_type')
            ->orderBy('effective_from', 'desc')
            ->orderBy('hour_tier_from')
            ->get();

        return response()->json(['data' => $items]);
    }

    public function store(OvertimeRateConfigRequest $request): JsonResponse
    {
        $this->rejectOverlapping($request);

        $config = OvertimeRateConfig::query()->create($request->validated());

        return response()->json(['data' => $config], 201);
    }

    public function show(OvertimeRateConfig $overtimeRateConfig): JsonResponse
    {
        return response()->json(['data' => $overtimeRateConfig]);
    }

    public function update(OvertimeRateConfigRequest $request, OvertimeRateConfig $overtimeRateConfig): JsonResponse
    {
        $validated = $request->validated();
        $payload = [];

        foreach (self::UPDATABLE_FIELDS as $field) {
            $payload[$field] = array_key_exists($field, $validated)
                ? $validated[$field]
                : $overtimeRateConfig->getAttribute($field);
        }

        // Cek overlap memakai nilai efektif (input baru + nilai lama), bukan hanya input parsial.
        $request->merge($payload);
        $this->rejectOverlapping($request);

        $overtimeRateConfig->update($payload);

        return response()->json(['data' => $overtimeRateConfig->refresh()]);
    }

    public function destroy(OvertimeRateConfig $overtimeRateConfig): JsonResponse
    {
        return $this->destroyModel($overtimeRateConfig);
    }

    /**
     * Overlap 2D (tanggal + tier) dilempar sebagai error_code agar kontrak respons konsisten.
     */
    private function rejectOverlapping(OvertimeRateConfigRequest $request): void
    {
        if ($request->hasOverlap()) {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_rate_overlap',
                'hr.overtime_rate_overlap',
            );
        }
    }
}
