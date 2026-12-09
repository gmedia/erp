<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\CashFlowForecast\StoreCashFlowForecastAdjustmentRequest;
use App\Http\Requests\CashFlowForecast\UpdateCashFlowForecastAdjustmentRequest;
use App\Http\Resources\CashFlowForecast\CashFlowForecastAdjustmentResource;
use App\Models\Branch;
use App\Models\CashFlowForecastAdjustment;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRUD penyesuaian manual proyeksi arus kas (T3B-PR3, #1047). Route key `ulid` (Rule 10).
 *
 * Isolasi cabang:
 * - Daftar: cabang pengguna + penyesuaian company-wide (branch null).
 * - Show: record cabang lain -> 404; record global oleh user ber-cabang tetap boleh dibaca.
 * - Ubah/hapus: dicek di FormRequest/Show SEBELUM validasi (lihat authorize()).
 */
class CashFlowForecastAdjustmentController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'scenario' => ['bail', 'nullable', 'string', Rule::in(CashFlowForecastAdjustment::SCENARIOS)],
            'per_page' => ['bail', 'nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['bail', 'nullable', 'string', 'max:100'],
        ]);

        $scopedBranchId = $this->resolveBranchScope(null);
        $companyId = $this->activeCompanyId($request);

        // Batas perusahaan (#1181): penyesuaian company-wide (branch null) milik perusahaan lain tidak boleh bocor.
        $items = CashFlowForecastAdjustment::query()
            ->with(['branch', 'creator'])
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->when($scopedBranchId !== null, fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('branch_id', $scopedBranchId)
                ->orWhereNull('branch_id')))
            ->when(isset($validated['scenario']), fn (Builder $query) => $query->where('scenario', $validated['scenario']))
            ->when(isset($validated['search']) && $validated['search'] !== '', fn (Builder $query) => $query->where(
                'description',
                'like',
                '%' . addcslashes($validated['search'], '%_\\') . '%',
            ))
            ->orderBy('expected_date')
            ->orderBy('id')
            ->paginate((int) ($validated['per_page'] ?? 15));

        return CashFlowForecastAdjustmentResource::collection($items)->response();
    }

    public function store(StoreCashFlowForecastAdjustmentRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $adjustment = CashFlowForecastAdjustment::query()->create([
            ...$validated,
            'branch_id' => $validated['branch_id'] ?? null,
            'company_id' => $this->resolveCompanyIdFor($validated['branch_id'] ?? null, $request),
            'currency' => strtoupper((string) ($validated['currency'] ?? 'IDR')),
            'is_active' => $validated['is_active'] ?? true,
            'created_by' => $request->user()?->id,
        ]);

        return (new CashFlowForecastAdjustmentResource($adjustment->load(['branch', 'creator'])))
            ->response()
            ->setStatusCode(201);
    }

    public function show(CashFlowForecastAdjustment $cashFlowForecastAdjustment): JsonResponse
    {
        $this->ensureReadable($cashFlowForecastAdjustment);

        return (new CashFlowForecastAdjustmentResource($cashFlowForecastAdjustment->load(['branch', 'creator'])))->response();
    }

    public function update(UpdateCashFlowForecastAdjustmentRequest $request, CashFlowForecastAdjustment $cashFlowForecastAdjustment): JsonResponse
    {
        $validated = $request->validated();

        if (array_key_exists('branch_id', $validated)) {
            $validated['company_id'] = $this->resolveCompanyIdFor($validated['branch_id'], $request);
        }

        if (array_key_exists('currency', $validated)) {
            $validated['currency'] = strtoupper((string) ($validated['currency'] ?? 'IDR'));
        }

        $cashFlowForecastAdjustment->update($validated);

        return (new CashFlowForecastAdjustmentResource($cashFlowForecastAdjustment->refresh()->load(['branch', 'creator'])))
            ->response();
    }

    public function destroy(CashFlowForecastAdjustment $cashFlowForecastAdjustment): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchScope(null);

        if ($scopedBranchId !== null) {
            if ($cashFlowForecastAdjustment->branch_id === null) {
                abort(403);
            }

            $this->ensureRecordInAllowedBranch($cashFlowForecastAdjustment->branch_id, $scopedBranchId);
        }

        return $this->destroyModel($cashFlowForecastAdjustment);
    }

    /**
     * Penyesuaian cabang lain -> 404; global boleh dibaca semua cabang.
     */
    private function ensureReadable(CashFlowForecastAdjustment $adjustment): void
    {
        if ($adjustment->branch_id === null) {
            return;
        }

        $this->ensureRecordInAllowedBranch($adjustment->branch_id, $this->resolveBranchScope(null));
    }

    /**
     * Perusahaan dari cabang; penyesuaian global memakai perusahaan aktif request (T4D-PR3a, #1082).
     */
    private function resolveCompanyIdFor(?int $branchId, Request $request): ?int
    {
        if ($branchId === null) {
            return $this->activeCompanyId($request);
        }

        return Branch::query()->whereKey($branchId)->value('company_id');
    }
}
