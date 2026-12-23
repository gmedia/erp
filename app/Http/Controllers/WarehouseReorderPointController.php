<?php

namespace App\Http\Controllers;

use App\Actions\Wms\CheckReorderPointsAction;
use App\Actions\Wms\CreateDraftPurchaseRequestFromReorderAction;
use App\Actions\Wms\IndexWarehouseReorderPointsAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Wms\GenerateReorderPurchaseRequestRequest;
use App\Http\Requests\Wms\StoreWarehouseReorderPointRequest;
use App\Http\Requests\Wms\UpdateWarehouseReorderPointRequest;
use App\Http\Resources\PurchaseRequests\PurchaseRequestResource;
use App\Http\Resources\Wms\LowStockAlertResource;
use App\Http\Resources\Wms\WarehouseReorderPointResource;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Models\WarehouseReorderPoint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Titik pemesanan ulang gudang & peringatan ATP rendah (T2B-PR5, #1000).
 *
 * Isolasi cabang: record di luar cabang yang diizinkan -> 404 seragam (tidak membocorkan eksistensi).
 */
class WarehouseReorderPointController extends Controller
{
    use ResolvesBranchScope, ResolvesCompanyScope;

    public function index(Request $request, IndexWarehouseReorderPointsAction $action): JsonResponse
    {
        $points = $action->execute($request, Auth::user(), $this->activeCompanyId($request));

        return WarehouseReorderPointResource::collection($points)->response();
    }

    public function store(StoreWarehouseReorderPointRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $validated['branch_id'] = $this->resolveWarehouseBranch((int) $validated['warehouse_id']);
        $validated['company_id'] = $this->resolvePointCompanyId($request, (int) $validated['branch_id']);
        $validated['created_by'] = Auth::id();
        $validated['updated_by'] = Auth::id();
        $validated['is_active'] = $validated['is_active'] ?? true;
        $validated['lead_time_days'] = $validated['lead_time_days'] ?? 7;

        $point = WarehouseReorderPoint::query()->create($validated);
        $point->load(['branch', 'warehouse', 'product', 'preferredSupplier']);

        return (new WarehouseReorderPointResource($point))->response()->setStatusCode(201);
    }

    public function show(WarehouseReorderPoint $warehouseReorderPoint): JsonResponse
    {
        $this->ensurePointInAllowedBranch($warehouseReorderPoint);

        $warehouseReorderPoint->load(['branch', 'warehouse', 'product', 'preferredSupplier']);

        return (new WarehouseReorderPointResource($warehouseReorderPoint))->response();
    }

    public function update(UpdateWarehouseReorderPointRequest $request, WarehouseReorderPoint $warehouseReorderPoint): JsonResponse
    {
        $this->ensurePointInAllowedBranch($warehouseReorderPoint);
        $this->abortUnlessCompanyInScope($request, $warehouseReorderPoint->company_id);

        $validated = $request->validated();

        if (array_key_exists('warehouse_id', $validated)) {
            $validated['branch_id'] = $this->resolveWarehouseBranch((int) $validated['warehouse_id']);
            $validated['company_id'] = $this->resolvePointCompanyId($request, (int) $validated['branch_id']);
        }

        $validated['updated_by'] = Auth::id();

        $warehouseReorderPoint->update($validated);
        $warehouseReorderPoint->load(['branch', 'warehouse', 'product', 'preferredSupplier']);

        return (new WarehouseReorderPointResource($warehouseReorderPoint))->response();
    }

    public function destroy(WarehouseReorderPoint $warehouseReorderPoint): JsonResponse
    {
        $this->ensurePointInAllowedBranch($warehouseReorderPoint);

        return $this->destroyModel($warehouseReorderPoint);
    }

    public function lowStock(Request $request, CheckReorderPointsAction $action): JsonResponse
    {
        $alerts = $action->execute(Auth::user(), [
            'branch_id' => $request->filled('branch_id') ? $request->integer('branch_id') : null,
            'warehouse_id' => $request->filled('warehouse_id') ? $request->integer('warehouse_id') : null,
            'product_id' => $request->filled('product_id') ? $request->integer('product_id') : null,
            'search' => is_string($request->input('search')) ? $request->input('search') : '',
            'company_id' => $this->activeCompanyId($request),
        ]);

        return LowStockAlertResource::collection($alerts)->response();
    }

    public function generatePurchaseRequest(
        GenerateReorderPurchaseRequestRequest $request,
        CreateDraftPurchaseRequestFromReorderAction $action,
    ): JsonResponse {
        $validated = $request->validated();

        $purchaseRequest = $action->execute(
            user: Auth::user(),
            lines: $validated['items'],
            departmentId: isset($validated['department_id']) ? (int) $validated['department_id'] : null,
            priority: $validated['priority'] ?? 'normal',
            notes: $validated['notes'] ?? null,
            companyId: $this->activeCompanyId($request),
        );

        return (new PurchaseRequestResource($purchaseRequest))->response()->setStatusCode(201);
    }

    protected function payloadReferences(): array
    {
        return [
            'product_id' => Product::class,
            'preferred_supplier_id' => Supplier::class,
        ];
    }

    /**
     * Cabang diambil dari gudang. Gudang di luar cabang user -> 404 seragam; gudang tanpa cabang -> 422.
     */
    private function resolveWarehouseBranch(int $warehouseId): int
    {
        $allowedBranchId = $this->resolveBranchScope(null);

        $warehouse = Warehouse::query()->whereKey($warehouseId)->first();

        if ($warehouse === null) {
            throw new NotFoundHttpException;
        }

        if ($warehouse->branch_id === null) {
            throw ApiErrorException::translated(422, 'wms.warehouse_branch_missing', 'wms.warehouse_branch_missing');
        }

        if ($allowedBranchId !== null && $warehouse->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }

        return (int) $warehouse->branch_id;
    }

    /**
     * company_id diturunkan dari cabang gudang (bukan dari header), lalu wajib sama dengan perusahaan
     * aktif request (403 company.scope_forbidden). Cabang tanpa company_id memakai perusahaan aktif.
     */
    private function resolvePointCompanyId(Request $request, int $branchId): int
    {
        $branchCompanyId = Branch::query()->whereKey($branchId)->value('company_id');

        if ($branchCompanyId === null) {
            return $this->activeCompanyId($request);
        }

        $this->abortUnlessCompanyInScope($request, (int) $branchCompanyId);

        return (int) $branchCompanyId;
    }

    private function ensurePointInAllowedBranch(WarehouseReorderPoint $point): void
    {
        $allowedBranchId = $this->resolveBranchScope(null);

        if ($allowedBranchId !== null && $point->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }
}
