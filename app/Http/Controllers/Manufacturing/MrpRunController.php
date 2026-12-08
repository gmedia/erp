<?php

namespace App\Http\Controllers\Manufacturing;

use App\Actions\Manufacturing\CalculateMrpPlanAction;
use App\Actions\Manufacturing\GenerateMrpRecommendationsAction;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Manufacturing\MrpRunRequest;
use App\Http\Resources\Manufacturing\MrpRunResource;
use App\Models\MrpRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * MRP Run (T4B-PR4, #1096). Rute memakai ULID; data dibatasi cabang (BranchScopeResolver).
 *
 * Cakupan cabang diperiksa SEBELUM validasi (anti-oracle 422 lintas cabang). Pengguna terbatas cabang selalu
 * menjalankan MRP pada cabangnya; permintaan ke cabang/gudang lain -> 403.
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

        $runs = MrpRun::query()
            ->with(['branch:id,name', 'warehouse:id,code,name', 'creator:id,name'])
            ->when($scopedBranchId !== null, fn ($builder) => $builder->where('branch_id', $scopedBranchId))
            ->when($request->filled('status'), fn ($builder) => $builder->where('status', $request->input('status')))
            ->when(is_string($search) && $search !== '', fn ($builder) => $builder->where('run_number', 'like', '%' . addcslashes($search, '%_\\') . '%'))
            ->orderByDesc('id')
            ->paginate($perPage);

        return MrpRunResource::collection($runs)->response();
    }

    public function show(MrpRun $mrpRun): JsonResponse
    {
        $this->ensureInScope($mrpRun);

        return $this->present($mrpRun);
    }

    public function store(Request $request, CalculateMrpPlanAction $action): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchScope(null);
        $requestedBranchId = $this->intOrNull($request->input('branch_id'));
        $requestedWarehouseId = $this->intOrNull($request->input('warehouse_id'));

        $this->ensureTargetBranchAllowed($requestedBranchId, $scopedBranchId);
        $this->ensureWarehouseInAllowedBranch($requestedWarehouseId, $scopedBranchId);

        $data = MrpRunRequest::create($request);

        if ($scopedBranchId !== null) {
            $data['branch_id'] = $scopedBranchId;
        }

        return $this->present($action->execute($data, Auth::id()), 201);
    }

    public function generate(Request $request, MrpRun $mrpRun, GenerateMrpRecommendationsAction $action): JsonResponse
    {
        $this->ensureInScope($mrpRun);

        $data = MrpRunRequest::generate($request, $mrpRun->id);

        return $this->present($action->execute($mrpRun, $data['line_ids'] ?? null, Auth::id()));
    }

    private function ensureInScope(MrpRun $run): void
    {
        $this->ensureRecordInAllowedBranch($run->branch_id, $this->resolveBranchScope(null));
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
