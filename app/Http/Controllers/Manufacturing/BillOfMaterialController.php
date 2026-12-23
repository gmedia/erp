<?php

namespace App\Http\Controllers\Manufacturing;

use App\Actions\Manufacturing\ManageBomVersionAction;
use App\Actions\Manufacturing\SaveBomAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Manufacturing\ExplodeBomRequest;
use App\Http\Requests\Manufacturing\SaveBomRequest;
use App\Http\Resources\Manufacturing\BomResource;
use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomRouting;
use App\Models\BomVersion;
use App\Models\Product;
use App\Services\Manufacturing\BomExploderService;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Auth\Access\AuthorizationException;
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
    use ResolvesCompanyScope;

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
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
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

        return BomResource::collection($headers)->additional(['summary' => $this->summary($scopedBranchId, $this->activeCompanyId($request))])->response();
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

        $data = SaveBomRequest::validate($request, scopedBranchId: $scopedBranchId);

        return $this->present($action->create($data, $scopedBranchId, $this->activeCompanyId($request)), 201);
    }

    public function update(Request $request, BomHeader $bom, SaveBomAction $action): JsonResponse
    {
        $this->ensureWritable($bom);
        $scopedBranchId = $this->resolveBranchScope(null);

        // Pengguna ber-cabang tidak boleh memindahkan/melepas cabang BOM (termasuk `branch_id: null`).
        if ($scopedBranchId !== null && $request->exists('branch_id') && $this->intOrNull($request->input('branch_id')) !== $scopedBranchId) {
            throw new AuthorizationException;
        }

        $currentVersion = $this->resolveEditedVersion($bom, $request->input('version_ulid'));

        $data = SaveBomRequest::validate($request, $bom, $currentVersion, $scopedBranchId);
        $this->stripBranchIfScoped($data);

        return $this->present($action->update($bom, $data, isset($data['version_ulid']) ? (string) $data['version_ulid'] : null));
    }

    public function destroy(BomHeader $bom, ManageBomVersionAction $action): JsonResponse
    {
        $this->ensureWritable($bom);

        // FK bom_routings.bill_of_material_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        $lineIds = BillOfMaterial::query()
            ->whereIn('bom_version_id', $bom->versions()->select('id'))
            ->select('id');

        if (BomRouting::query()->whereIn('bill_of_material_id', $lineIds)->exists()) {
            throw ApiErrorException::translated(422, 'manufacturing.bom_routing_in_use', 'manufacturing.bom_routing_in_use');
        }

        $action->delete($bom);

        return response()->json(null, 204);
    }

    public function activate(BomHeader $bom, string $version, ManageBomVersionAction $action): JsonResponse
    {
        $this->ensureWritable($bom);
        $action->activate($bom, $this->resolveVersion($bom, $version));

        return $this->present($bom);
    }

    public function archiveVersion(BomHeader $bom, string $version, ManageBomVersionAction $action): JsonResponse
    {
        $this->ensureWritable($bom);
        $action->archive($bom, $this->resolveVersion($bom, $version));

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
        $scopedBranchId = $this->resolveBranchScope(null);
        $companyId = $this->activeCompanyId($request);
        // Gudang milik perusahaan lain ditolak 403 seragam SEBELUM validasi (anti-oracle biaya lintas perusahaan).
        $this->abortUnlessWarehouseInCompanyScope($request, $request->input('warehouse_id'));
        // Gudang lintas cabang ditolak SEBELUM validasi (anti-oracle) agar biaya cabang lain tidak bocor.
        $this->ensureWarehouseInAllowedBranch($this->intOrNull($request->input('warehouse_id')), $scopedBranchId);
        $query = ExplodeBomRequest::validate($request);

        $version = isset($query['version_ulid']) ? $this->resolveVersion($bom, (string) $query['version_ulid']) : null;

        $result = $exploder->explode(
            $bom,
            (string) ($query['quantity'] ?? '1'),
            $version,
            isset($query['warehouse_id']) ? (int) $query['warehouse_id'] : null,
            $scopedBranchId,
            $companyId,
        );

        return response()->json(['data' => $result]);
    }

    protected function payloadReferences(): array
    {
        return [
            'finished_product_id' => Product::class,
            'lines.*.raw_material_id' => Product::class,
        ];
    }

    /**
     * Ringkasan KPI daftar BOM (tidak terpengaruh filter pencarian), dibatasi cakupan cabang pengguna.
     *
     * @return array{total_boms: int, active_versions: int, draft_versions: int, avg_components: string}
     */
    private function summary(?int $scopedBranchId, int $companyId): array
    {
        $inScope = function ($query) use ($scopedBranchId, $companyId) {
            CompanyQueryScope::apply($query, $companyId);

            return $query->when(
                $scopedBranchId !== null,
                fn ($inner) => $inner->where(fn ($branch) => $branch->where('branch_id', $scopedBranchId)->orWhereNull('branch_id')),
            );
        };

        $byStatus = BomVersion::query()
            ->whereHas('header', $inScope)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $active = (int) ($byStatus[BomVersion::STATUS_ACTIVE] ?? 0);
        $componentLines = BillOfMaterial::query()
            ->whereIn('bom_version_id', BomVersion::query()->whereHas('header', $inScope)->where('status', BomVersion::STATUS_ACTIVE)->select('id'))
            ->count();

        return [
            'total_boms' => $inScope(BomHeader::query())->count(),
            'active_versions' => $active,
            'draft_versions' => (int) ($byStatus[BomVersion::STATUS_DRAFT] ?? 0),
            'avg_components' => $active > 0 ? bcdiv((string) $componentLines, (string) $active, 1) : '0.0',
        ];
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

    /**
     * Versi yang diedit PUT: ULID eksplisit (404 bila bukan milik header) atau draft terbaru (sama dengan
     * {@see SaveBomAction}), dipakai untuk validasi rentang tanggal parsial.
     */
    private function resolveEditedVersion(BomHeader $bom, mixed $versionUlid): ?BomVersion
    {
        if (is_string($versionUlid) && strlen($versionUlid) === 26) {
            return $this->resolveVersion($bom, $versionUlid);
        }

        if ($versionUlid !== null) {
            return null; // bentuk tidak valid: ditolak validasi (422)
        }

        return BomVersion::query()
            ->where('bom_header_id', $bom->id)
            ->where('status', BomVersion::STATUS_DRAFT)
            ->orderByDesc('version_number')
            ->first();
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
