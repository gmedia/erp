<?php

namespace App\Http\Controllers\Performance;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Performance\SaveKpiIndicatorRequest;
use App\Http\Resources\Performance\KpiIndicatorResource;
use App\Models\KpiIndicator;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Indikator KPI (T6D-PR3, #1393). URL publik memakai `ulid` (Rule 10). Indikator yang sudah
 * dinilai tidak dapat dihapus (422 `performance.indicator_in_use`).
 */
class KpiIndicatorController extends Controller
{
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $indicators = KpiIndicator::query()
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $this->activeCompanyId($request)))
            ->orderBy('code')
            ->orderByDesc('id')
            ->paginate($perPage);

        return KpiIndicatorResource::collection($indicators)->response();
    }

    public function show(Request $request, KpiIndicator $kpiIndicator): JsonResponse
    {
        return (new KpiIndicatorResource($kpiIndicator))->response();
    }

    public function store(SaveKpiIndicatorRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->stampActiveCompany($request, $validated);
        $this->assertUniqueCode($companyId, $validated['code']);

        $indicator = KpiIndicator::query()->create([
            ...$validated,
            'max_score' => $validated['max_score'] ?? 100,
            'is_active' => $validated['is_active'] ?? true,
        ]);

        return (new KpiIndicatorResource($indicator->refresh()))->response()->setStatusCode(201);
    }

    public function update(SaveKpiIndicatorRequest $request, KpiIndicator $kpiIndicator): JsonResponse
    {
        $validated = $request->validated();

        if (array_key_exists('code', $validated)) {
            $this->assertUniqueCode((int) $kpiIndicator->company_id, $validated['code'], $kpiIndicator->id);
        }

        $kpiIndicator->update($validated);

        return (new KpiIndicatorResource($kpiIndicator->refresh()))->response();
    }

    public function destroy(Request $request, KpiIndicator $kpiIndicator): JsonResponse
    {
        return DB::transaction(function () use ($kpiIndicator): JsonResponse {
            /** @var KpiIndicator $locked */
            $locked = KpiIndicator::query()->whereKey($kpiIndicator->id)->lockForUpdate()->firstOrFail();

            if ($locked->scores()->exists()) {
                throw ApiErrorException::translated(422, 'performance.indicator_in_use', 'performance.indicator_in_use');
            }

            return $this->destroyModel($locked);
        });
    }

    /**
     * Kode indikator unik per perusahaan (422 seragam, bukan 500 dari constraint).
     */
    private function assertUniqueCode(int $companyId, string $code, ?int $ignoreId = null): void
    {
        $exists = KpiIndicator::query()
            ->where('company_id', $companyId)
            ->where('code', $code)
            ->when($ignoreId !== null, fn (Builder $q) => $q->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw ApiErrorException::translated(422, 'performance.indicator_duplicate', 'performance.indicator_duplicate');
        }
    }
}
