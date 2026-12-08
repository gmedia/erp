<?php

namespace App\Http\Controllers\Manufacturing;

use App\Actions\Manufacturing\CalculateMrpPlanAction;
use App\Actions\Manufacturing\GenerateMrpRecommendationsAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Manufacturing\MrpRunRequest;
use App\Http\Resources\Manufacturing\MrpRunResource;
use App\Models\Branch;
use App\Models\MrpRun;
use App\Models\Warehouse;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * MRP Run (T4B-PR4, #1096). Rute memakai ULID; data dibatasi cabang (BranchScopeResolver).
 *
 * Cakupan perusahaan aktif + cabang diperiksa SEBELUM validasi (anti-oracle 422 lintas cabang/perusahaan).
 * `view_all_branches` tidak melintasi batas perusahaan. Pengguna terbatas cabang selalu menjalankan MRP pada
 * cabangnya; permintaan ke cabang/gudang lain (atau gudang tanpa cabang) -> 403. Record asing -> 404 seragam.
 */
class MrpRunController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['bail', 'nullable', 'string', 'in:' . implode(',', [MrpRun::STATUS_COMPLETED, MrpRun::STATUS_RECOMMENDATIONS_GENERATED])],
            'branch_id' => ['bail', 'nullable', 'integer'],
            'per_page' => ['bail', 'nullable', 'integer'],
        ]);

        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $search = $request->input('search');
        $activeCompanyId = app(CompanyScopeResolver::class)->resolve($request);
        $allowedBranchIds = $this->allowedBranchIds($activeCompanyId);

        $runs = MrpRun::query()
            ->with(['branch:id,name', 'warehouse:id,code,name', 'creator:id,name'])
            ->when($activeCompanyId !== null, fn ($builder) => $builder
                ->where('company_id', $activeCompanyId)
                ->where(fn ($inner) => $inner->whereNull('branch_id')->orWhereIn('branch_id', $allowedBranchIds ?? [])))
            ->when($scopedBranchId !== null, fn ($builder) => $builder->where('branch_id', $scopedBranchId))
            ->when($request->filled('status'), fn ($builder) => $builder->where('status', $request->input('status')))
            ->when(is_string($search) && $search !== '', fn ($builder) => $builder->where('run_number', 'like', '%' . addcslashes($search, '%_\\') . '%'))
            ->orderByDesc('id')
            ->paginate($perPage);

        return MrpRunResource::collection($runs)->response();
    }

    public function show(Request $request, MrpRun $mrpRun): JsonResponse
    {
        $this->ensureInScope($request, $mrpRun);

        return $this->present($mrpRun);
    }

    public function store(Request $request, CalculateMrpPlanAction $action): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchScope(null);
        $requestedBranchId = $this->intOrNull($request->input('branch_id'));
        $requestedWarehouseId = $this->intOrNull($request->input('warehouse_id'));
        $activeCompanyId = app(CompanyScopeResolver::class)->resolve($request);
        $allowedBranchIds = $this->allowedBranchIds($activeCompanyId);

        $this->ensureTargetBranchAllowed($requestedBranchId, $scopedBranchId);
        $this->ensureWarehouseInAllowedBranch($requestedWarehouseId, $scopedBranchId);
        $this->ensureTargetInCompany($requestedBranchId, $requestedWarehouseId, $scopedBranchId, $allowedBranchIds);

        $data = MrpRunRequest::create($request);

        if ($scopedBranchId !== null) {
            $data['branch_id'] = $scopedBranchId;
        }

        return $this->present($action->execute($data, Auth::id(), $activeCompanyId, $allowedBranchIds), 201);
    }

    public function generate(Request $request, MrpRun $mrpRun, GenerateMrpRecommendationsAction $action): JsonResponse
    {
        $this->ensureInScope($request, $mrpRun);

        $data = MrpRunRequest::generate($request, $mrpRun->id);

        return $this->present($action->execute($mrpRun, $data['line_ids'] ?? null, Auth::id()));
    }

    /**
     * Cabang yang boleh diakses di perusahaan aktif; null bila tidak ada perusahaan (instalasi tanpa perusahaan).
     *
     * @return list<int>|null
     */
    private function allowedBranchIds(?int $activeCompanyId): ?array
    {
        return $activeCompanyId !== null
            ? app(BranchScopeResolver::class)->allowedBranchIds(Auth::user(), $activeCompanyId)
            : null;
    }

    /**
     * Cabang/gudang tujuan wajib berada di perusahaan aktif dan cabang yang diizinkan. Gudang tanpa cabang
     * ditolak (tidak dapat dibuktikan milik perusahaan/cabang). Id yang tidak ada dibiarkan ke validasi `exists`.
     *
     * @param  list<int>|null  $allowedBranchIds
     *
     * @throws AuthorizationException
     */
    private function ensureTargetInCompany(?int $branchId, ?int $warehouseId, ?int $scopedBranchId, ?array $allowedBranchIds): void
    {
        if ($branchId !== null && $allowedBranchIds !== null
            && ! in_array($branchId, $allowedBranchIds, true)
            && Branch::query()->whereKey($branchId)->exists()) {
            throw new AuthorizationException;
        }

        if ($warehouseId === null) {
            return;
        }

        $warehouse = Warehouse::query()->whereKey($warehouseId)->first(['id', 'branch_id']);

        if ($warehouse === null) {
            return;
        }

        $warehouseBranchId = $warehouse->branch_id !== null ? (int) $warehouse->branch_id : null;

        if (($warehouseBranchId === null && ($scopedBranchId !== null || $allowedBranchIds !== null))
            || ($warehouseBranchId !== null && $allowedBranchIds !== null && ! in_array($warehouseBranchId, $allowedBranchIds, true))) {
            throw new AuthorizationException;
        }
    }

    /**
     * Cakupan cabang + perusahaan aktif; setiap ketidakcocokan menjadi 404 seragam dan diperiksa SEBELUM
     * validasi aksi (anti-oracle). Run tanpa cabang tetap wajib milik perusahaan aktif.
     */
    private function ensureInScope(Request $request, MrpRun $run): void
    {
        $this->ensureRecordInAllowedBranch($run->branch_id !== null ? (int) $run->branch_id : null, $this->resolveBranchScope(null));

        $activeCompanyId = app(CompanyScopeResolver::class)->resolve($request);

        if ($activeCompanyId === null) {
            return;
        }

        $runCompanyId = $run->company_id ?? $run->branch?->company_id;

        if ($runCompanyId === null || (int) $runCompanyId !== $activeCompanyId) {
            throw new NotFoundHttpException;
        }

        if ($run->branch_id !== null && ! in_array((int) $run->branch_id, $this->allowedBranchIds($activeCompanyId) ?? [], true)) {
            throw new NotFoundHttpException;
        }
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_scalar($value) && ! is_bool($value) && is_numeric($value) ? (int) $value : null;
    }

    private function present(MrpRun $run, int $status = 200): JsonResponse
    {
        $run->refresh()->load(MrpRun::DETAIL_RELATIONS);

        return (new MrpRunResource($run))->response()->setStatusCode($status);
    }
}
