<?php

namespace App\Http\Controllers\Hr;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Hr\OvertimeRateConfigRequest;
use App\Models\OvertimeRateConfig;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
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

        $search = $request->query('search');
        $search = is_string($search) ? mb_substr(trim($search), 0, 100) : '';

        $rawPerPage = $request->query('per_page');
        $perPage = is_string($rawPerPage) && filter_var($rawPerPage, FILTER_VALIDATE_INT) !== false
            ? (int) $rawPerPage
            : 15;
        $perPage = min(max($perPage, 1), 100);

        $items = OvertimeRateConfig::query()
            ->when($dayType !== null, fn ($query) => $query->where('day_type', $dayType))
            ->when($search !== '', fn ($query) => $this->applySearch($query, $search))
            ->orderBy('day_type')
            ->orderBy('effective_from', 'desc')
            ->orderBy('hour_tier_from')
            ->paginate($perPage);

        return response()->json($items);
    }

    public function store(OvertimeRateConfigRequest $request): JsonResponse
    {
        $this->rejectOverlapping($request);

        $config = $this->persist(fn () => OvertimeRateConfig::query()->create($request->validated()));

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

        // PUT/PATCH parsial: field yang tidak dikirim mempertahankan nilai tersimpan.
        foreach (self::UPDATABLE_FIELDS as $field) {
            $payload[$field] = array_key_exists($field, $validated)
                ? $validated[$field]
                : $overtimeRateConfig->getAttribute($field);
        }

        $this->rejectOverlapping($request);

        $config = $this->persist(function () use ($overtimeRateConfig, $payload): OvertimeRateConfig {
            $overtimeRateConfig->update($payload);

            return $overtimeRateConfig->refresh();
        });

        return response()->json(['data' => $config]);
    }

    public function destroy(OvertimeRateConfig $overtimeRateConfig): JsonResponse
    {
        return $this->destroyModel($overtimeRateConfig);
    }

    /**
     * Cari berdasarkan tipe hari (kode) atau lapisan jam (angka sama dengan tier awal/akhir).
     *
     * @param  Builder<OvertimeRateConfig>  $query
     */
    private function applySearch(Builder $query, string $search): void
    {
        $like = '%' . addcslashes($search, '\\%_') . '%';

        $query->where(function (Builder $inner) use ($like, $search): void {
            $inner->where('day_type', 'like', $like);

            if (preg_match('/^\d{1,2}$/', $search) === 1) {
                $inner->orWhere('hour_tier_from', (int) $search)
                    ->orWhere('hour_tier_to', (int) $search);
            }
        });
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

    /**
     * Tangkap 1062 (duplicate key ot_rate_day_eff_tier_uniq) bila dua permintaan lolos pre-check
     * bersamaan; dipetakan ke 422 overlap, bukan 500.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function persist(callable $write): mixed
    {
        try {
            return $write();
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw ApiErrorException::translated(
                    422,
                    'hr.overtime_rate_overlap',
                    'hr.overtime_rate_overlap',
                );
            }

            throw $exception;
        }
    }
}
