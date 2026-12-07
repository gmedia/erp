<?php

namespace App\Http\Controllers\Manufacturing;

use App\Actions\Manufacturing\ManageBomVersionAction;
use App\Actions\Manufacturing\SaveBomAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Manufacturing\ExplodeBomRequest;
use App\Http\Requests\Manufacturing\SaveBomRequest;
use App\Http\Resources\Manufacturing\BomResource;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Services\Manufacturing\BomExploderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Bill of Materials multi-level berversi (T4B-PR2, #1080). Rute memakai ULID header (`{bom}`) dan ULID versi.
 *
 * Cakupan cabang: BOM tanpa cabang (`branch_id` null) = BOM bersama yang terbaca semua cabang; mengubahnya
 * hanya oleh pengguna tanpa batasan cabang. Cakupan diperiksa SEBELUM validasi (anti-oracle lintas cabang).
 */
class BillOfMaterialController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'finished_product_id' => ['bail', 'nullable', 'integer'],
            'is_active' => ['bail', 'nullable', 'in:0,1,true,false'],
            'per_page' => ['bail', 'nullable', 'integer'],
        ]);

        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $search = $request->input('search');

        $headers = BomHeader::query()
            ->with(BomHeader::RESOURCE_RELATIONS)
            ->when($scopedBranchId !== null, fn ($query) => $query->where(fn ($inner) => $inner->where('branch_id', $scopedBranchId)->orWhereNull('branch_id')))
            ->when($request->filled('finished_product_id'), fn ($query) => $query->where('finished_product_id', (int) $request->input('finished_product_id')))
            ->when($request->filled('is_active'), fn ($query) => $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN)))
            ->when(is_string($search) && $search !== '', function ($query) use ($search) {
                $like = '%' . addcslashes($search, '%_\\') . '%';

                $query->where(fn ($inner) => $inner->where('code', 'like', $like)->orWhere('name', 'like', $like));
            })
            ->orderByDesc('id')
            ->paginate($perPage);

        return BomResource::collection($headers)->response();
    }

    public function show(BomHeader $bom): JsonResponse
    {
        $this->ensureReadable($bom);

        return $this->present($bom);
    }

    public function store(Request $request, SaveBomAction $action): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchScope(null);
        $this->ensureTargetBranchAllowed($this->intOrNull($request->input('branch_id')), $scopedBranchId);

        $data = SaveBomRequest::validate($request);

        return $this->present($action->create($data, $scopedBranchId), 201);
    }

    public function update(Request $request, BomHeader $bom, SaveBomAction $action): JsonResponse
    {
        $this->ensureWritable($bom);
        $this->ensureTargetBranchAllowed($this->intOrNull($request->input('branch_id')), $this->resolveBranchScope(null));

        $versionUlid = $request->input('version_ulid');
        $currentVersion = is_string($versionUlid) && strlen($versionUlid) === 26
            ? BomVersion::query()->where('bom_header_id', $bom->id)->where('ulid', strtolower($versionUlid))->first()
            : null;

        $data = SaveBomRequest::validate($request, $bom, $currentVersion);

        return $this->present($action->update($bom, $data, isset($data['version_ulid']) ? (string) $data['version_ulid'] : null));
    }

    public function destroy(BomHeader $bom, ManageBomVersionAction $action): JsonResponse
    {
        $this->ensureWritable($bom);
        $action->delete($bom);

        return response()->json(null, 204);
    }

    public function activate(BomHeader $bom, string $version, ManageBomVersionAction $action): JsonResponse
    {
        $this->ensureWritable($bom);
        $action->activate($bom, $this->resolveVersion($bom, $version));

        return $this->present($bom);
    }

    public function cloneVersion(BomHeader $bom, string $version, ManageBomVersionAction $action): JsonResponse
    {
        $this->ensureWritable($bom);
        $action->cloneVersion($bom, $this->resolveVersion($bom, $version));

        return $this->present($bom, 201);
    }

    public function explode(Request $request, BomHeader $bom, BomExploderService $exploder): JsonResponse
    {
        $this->ensureReadable($bom);
        $query = ExplodeBomRequest::validate($request);

        $version = isset($query['version_ulid']) ? $this->resolveVersion($bom, (string) $query['version_ulid']) : null;

        $result = $exploder->explode(
            $bom,
            (string) ($query['quantity'] ?? '1'),
            $version,
            isset($query['warehouse_id']) ? (int) $query['warehouse_id'] : null,
        );

        return response()->json(['data' => $result]);
    }

    private function ensureReadable(BomHeader $bom): void
    {
        if ($bom->branch_id !== null) {
            $this->ensureRecordInAllowedBranch($bom->branch_id, $this->resolveBranchScope(null));
        }
    }

    /**
     * BOM bersama (tanpa cabang) hanya boleh diubah pengguna tanpa batasan cabang.
     */
    private function ensureWritable(BomHeader $bom): void
    {
        $scopedBranchId = $this->resolveBranchScope(null);

        if ($scopedBranchId !== null && $bom->branch_id !== $scopedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    private function resolveVersion(BomHeader $bom, string $ulid): BomVersion
    {
        $version = strlen($ulid) === 26
            ? BomVersion::query()->where('bom_header_id', $bom->id)->where('ulid', strtolower($ulid))->first()
            : null;

        return $version ?? throw ApiErrorException::translated(404, 'manufacturing.bom_version_not_found', 'manufacturing.bom_version_not_found');
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_scalar($value) && ! is_bool($value) && is_numeric($value) ? (int) $value : null;
    }

    private function present(BomHeader $bom, int $status = 200): JsonResponse
    {
        $bom->refresh()->load(BomHeader::RESOURCE_RELATIONS);

        return (new BomResource($bom))->response()->setStatusCode($status);
    }
}
