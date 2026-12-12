<?php

namespace App\Http\Controllers\Wms;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Wms\Concerns\ResolvesWmsScope;
use App\Http\Requests\Wms\ProductLotStoreRequest;
use App\Http\Requests\Wms\ProductLotUpdateRequest;
use App\Http\Resources\Wms\ProductLotResource;
use App\Http\Resources\Wms\StockMovementLotTraceResource;
use App\Models\ProductLot;
use App\Models\Warehouse;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Lot produk & traceability (T2B-PR3, #1014). URL publik memakai `ulid` (Rule 10).
 *
 * Otorisasi cabang: lot atau gudang di luar cabang user -> 404 SEBELUM validasi payload.
 * Field stok (`qty_on_hand`, `qty_reserved`, `unit_cost`) hanya diisi server, tidak pernah dari klien.
 */
class ProductLotController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesWmsScope;

    private const SORTABLE = ['lot_number', 'expiry_date', 'qty_on_hand', 'status', 'created_at'];

    private const STATUSES = [
        ProductLot::STATUS_ACTIVE,
        ProductLot::STATUS_QUARANTINE,
        ProductLot::STATUS_REJECTED,
        ProductLot::STATUS_EXPIRED,
        ProductLot::STATUS_DEPLETED,
    ];

    private const MAX_DAYS = 3650;

    public function index(Request $request): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $filters = $this->parseListFilters($request, self::SORTABLE, self::STATUSES);
        $productId = $this->parsePositiveId($request->input('product_id'));
        $warehouseId = $this->parsePositiveId($request->input('warehouse_id'));
        $expiringWithin = $this->boundedDays($request->input('expiring_within_days'));

        $lots = $this->baseQuery($this->activeCompanyId($request))
            ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->when($filters['search'] !== '', fn ($q) => $q->where(fn ($sub) => $sub
                ->where('lot_number', 'like', $filters['term'])
                ->orWhereHas('product', fn ($p) => $p->where('code', 'like', $filters['term'])->orWhere('name', 'like', $filters['term']))
                ->orWhereHas('warehouse', fn ($w) => $w->where('code', 'like', $filters['term'])->orWhere('name', 'like', $filters['term']))))
            ->when($productId !== null, fn ($q) => $q->where('product_id', $productId))
            ->when($warehouseId !== null, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->when($filters['status'] !== null, fn ($q) => $q->where('status', $filters['status']))
            ->when($expiringWithin !== null, fn ($q) => $q
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '<=', Carbon::today()->addDays($expiringWithin)))
            ->when($request->boolean('expired_only'), fn ($q) => $q
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '<', Carbon::today()))
            ->when($request->boolean('available_only'), fn ($q) => $q->whereColumn('qty_on_hand', '>', 'qty_reserved'))
            ->orderBy($filters['sort'], $filters['direction'])
            ->orderBy('id', $filters['direction'])
            ->paginate($filters['per_page']);

        return ProductLotResource::collection($lots)->response();
    }

    /**
     * Lot aktif berstok yang kedaluwarsa dalam `days` hari. Lot yang sudah lewat ikut bila `include_expired`.
     */
    public function expiring(Request $request): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $days = $this->boundedDays($request->input('days')) ?? 30;
        $includeExpired = $request->has('include_expired') ? $request->boolean('include_expired') : true;
        $today = Carbon::today();
        $productId = $this->parsePositiveId($request->input('product_id'));
        $warehouseId = $this->parsePositiveId($request->input('warehouse_id'));

        $lots = $this->baseQuery($this->activeCompanyId($request))
            ->where('status', ProductLot::STATUS_ACTIVE)
            ->where('qty_on_hand', '>', 0)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', $today->copy()->addDays($days))
            ->when(! $includeExpired, fn ($q) => $q->whereDate('expiry_date', '>=', $today))
            ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->when($productId !== null, fn ($q) => $q->where('product_id', $productId))
            ->when($warehouseId !== null, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->get();

        return ProductLotResource::collection($lots)->response();
    }

    /**
     * Gudang di luar cabang -> 404 SEBELUM validasi. `company_id` diturunkan dari cabang gudang.
     */
    public function store(Request $request): JsonResponse
    {
        $this->ensureWarehouseIdInScope($request->input('warehouse_id'));
        $this->ensureProductInScope($request->input('product_id'));
        $this->ensureProductInCompanyScope($request, $request->input('product_id'));

        $storeRequest = ProductLotStoreRequest::createFrom($request);
        $validator = Validator::make($request->all(), $storeRequest->rules());
        foreach ($storeRequest->after() as $check) {
            $validator->after(fn ($v) => $check($v));
        }

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $validated = $validator->validated();
        $branchId = $this->warehouseBranchOrFail((int) $validated['warehouse_id']);

        if ($this->lotNumberExists((int) $validated['product_id'], (int) $validated['warehouse_id'], (string) $validated['lot_number'])) {
            throw ApiErrorException::translated(422, 'wms.lot_number_duplicate', 'wms.lot_number_duplicate');
        }

        try {
            $lot = ProductLot::query()->create([
                ...$validated,
                'branch_id' => $branchId,
                'company_id' => $this->companyIdForBranch($branchId),
                'qty_on_hand' => '0.00',
                'qty_reserved' => '0.00',
                'unit_cost' => '0.00',
                'status' => $validated['status'] ?? ProductLot::STATUS_ACTIVE,
            ]);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw ApiErrorException::translated(422, 'wms.lot_number_duplicate', 'wms.lot_number_duplicate');
            }

            throw $exception;
        }

        return $this->present($lot, 201);
    }

    public function show(ProductLot $productLot): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($productLot->branch_id, $this->resolveBranchScope(null));

        return $this->present($productLot);
    }

    /**
     * Cabang lot dicek SEBELUM validasi payload (404 seragam). Field immutable tetap dibuang (`unset`)
     * sebagai lapis kedua di samping aturan `missing`.
     */
    public function update(Request $request, ProductLot $productLot): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($productLot->branch_id, $this->resolveBranchScope(null));

        $updateRequest = ProductLotUpdateRequest::createFrom($request);
        $validator = Validator::make($request->all(), $updateRequest->rules());
        $validator->after(fn ($v) => $updateRequest->assertEffectiveDates($v, $productLot));

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $validated = $validator->validated();

        foreach (['product_id', 'warehouse_id', 'branch_id', 'lot_number', 'qty_on_hand', 'qty_reserved', 'unit_cost'] as $immutable) {
            unset($validated[$immutable]);
        }

        if (array_key_exists('status', $validated) && $productLot->status === ProductLot::STATUS_DEPLETED) {
            throw ApiErrorException::translated(422, 'wms.lot_depleted_immutable', 'wms.lot_depleted_immutable');
        }

        $productLot->update($validated);

        return $this->present($productLot);
    }

    public function trace(Request $request, ProductLot $productLot): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($productLot->branch_id, $this->resolveBranchScope(null));

        $timeline = $this->traceTimeline('product_lot_id', $productLot->id, 'serial:id,ulid,serial_number');

        return response()->json([
            'data' => [
                'lot' => (new ProductLotResource($this->loadRelations($productLot)))->toArray($request),
                'timeline' => StockMovementLotTraceResource::collection($timeline)->toArray($request),
            ],
        ]);
    }

    /**
     * Cabang gudang wajib ada; gudang tanpa cabang -> 422 `wms.warehouse_branch_missing` (dengan error_code).
     */
    private function warehouseBranchOrFail(int $warehouseId): int
    {
        $branchId = Warehouse::query()->whereKey($warehouseId)->value('branch_id');

        if ($branchId === null) {
            throw ApiErrorException::translated(422, 'wms.warehouse_branch_missing', 'wms.warehouse_branch_missing');
        }

        return (int) $branchId;
    }

    private function lotNumberExists(int $productId, int $warehouseId, string $lotNumber): bool
    {
        return ProductLot::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->where('lot_number', $lotNumber)
            ->exists();
    }

    private function baseQuery(?int $companyId = null): Builder
    {
        return ProductLot::query()
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->with(['branch:id,name', 'product:id,code,name,tracking_mode,picking_strategy', 'warehouse:id,code,name'])
            ->withCount('serials');
    }

    private function loadRelations(ProductLot $lot): ProductLot
    {
        return $lot->load(['branch:id,name', 'product:id,code,name,tracking_mode,picking_strategy', 'warehouse:id,code,name'])
            ->loadCount('serials');
    }

    private function present(ProductLot $lot, int $status = 200): JsonResponse
    {
        return (new ProductLotResource($this->loadRelations($lot)))->response()->setStatusCode($status);
    }

    /**
     * Batas hari 0..3650 dari input; non-digit, bool, array -> null.
     */
    private function boundedDays(mixed $value): ?int
    {
        $days = $this->parseNonNegativeInt($value);

        return $days === null ? null : min($days, self::MAX_DAYS);
    }
}
