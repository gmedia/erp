<?php

namespace App\Http\Controllers\Wms;

use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Wms\Concerns\ResolvesWmsScope;
use App\Http\Requests\Wms\ProductSerialUpdateRequest;
use App\Http\Resources\Wms\ProductSerialResource;
use App\Http\Resources\Wms\StockMovementLotTraceResource;
use App\Models\ProductSerial;
use App\Models\StockMovementLot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Serial produk & traceability (T2B-PR3, #1014). URL publik memakai `ulid` (Rule 10).
 *
 * Cabang serial di luar cabang user -> 404 SEBELUM validasi payload.
 * Identitas dan relasi serial bersifat immutable; hanya garansi dan catatan yang boleh diubah.
 */
class ProductSerialController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesWmsScope;

    private const SORTABLE = ['serial_number', 'status', 'warranty_end_date', 'created_at'];

    private const STATUSES = [
        ProductSerial::STATUS_IN_STOCK,
        ProductSerial::STATUS_RESERVED,
        ProductSerial::STATUS_DISPATCHED,
        ProductSerial::STATUS_RETURNED,
        ProductSerial::STATUS_SCRAPPED,
    ];

    private const IMMUTABLE = [
        'serial_number',
        'product_id',
        'warehouse_id',
        'branch_id',
        'status',
        'product_lot_id',
        'goods_receipt_item_id',
        'delivery_order_item_id',
    ];

    public function index(Request $request): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $search = $this->stringParam($request, 'search');
        $term = '%' . addcslashes($search, '%_\\') . '%';
        $sort = is_string($request->input('sort')) && in_array($request->input('sort'), self::SORTABLE, true)
            ? (string) $request->input('sort')
            : 'created_at';
        $direction = $request->input('direction') === 'asc' ? 'asc' : 'desc';
        $perPage = min(max($this->parseNonNegativeInt($request->input('per_page')) ?? 15, 1), 100);
        $productId = $this->parsePositiveId($request->input('product_id'));
        $warehouseId = $this->parsePositiveId($request->input('warehouse_id'));
        $lotId = $this->parsePositiveId($request->input('product_lot_id'));
        $status = is_string($request->input('status')) && in_array($request->input('status'), self::STATUSES, true)
            ? (string) $request->input('status')
            : null;

        $serials = ProductSerial::query()
            ->with(['branch:id,name', 'product:id,code,name,tracking_mode', 'warehouse:id,code,name', 'lot:id,ulid,lot_number,expiry_date'])
            ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->when($search !== '', fn ($q) => $q->where(fn ($sub) => $sub
                ->where('serial_number', 'like', $term)
                ->orWhereHas('product', fn ($p) => $p->where('code', 'like', $term)->orWhere('name', 'like', $term))))
            ->when($productId !== null, fn ($q) => $q->where('product_id', $productId))
            ->when($warehouseId !== null, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->when($lotId !== null, fn ($q) => $q->where('product_lot_id', $lotId))
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->orderBy($sort, $direction)
            ->orderBy('id', $direction)
            ->paginate($perPage);

        return ProductSerialResource::collection($serials)->response();
    }

    public function show(ProductSerial $productSerial): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($productSerial->branch_id, $this->resolveBranchScope(null));

        return $this->present($productSerial);
    }

    /**
     * Cabang serial dicek SEBELUM validasi payload (404 seragam). Field immutable dibuang (`unset`)
     * sebagai lapis kedua di samping aturan `missing`.
     */
    public function update(Request $request, ProductSerial $productSerial): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($productSerial->branch_id, $this->resolveBranchScope(null));

        $rules = ProductSerialUpdateRequest::createFrom($request)->rules();
        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $validated = $validator->validated();

        foreach (self::IMMUTABLE as $immutable) {
            unset($validated[$immutable]);
        }

        $productSerial->update($validated);

        return $this->present($productSerial);
    }

    public function trace(ProductSerial $productSerial): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($productSerial->branch_id, $this->resolveBranchScope(null));

        $timeline = StockMovementLot::query()
            ->where('stock_movement_lots.product_serial_id', $productSerial->id)
            ->join('stock_movements', 'stock_movements.id', '=', 'stock_movement_lots.stock_movement_id')
            ->orderBy('stock_movements.moved_at')
            ->orderBy('stock_movement_lots.id')
            ->select('stock_movement_lots.*')
            ->with(['stockMovement.warehouse:id,code,name', 'lot:id,ulid,lot_number'])
            ->get();

        return response()->json([
            'data' => [
                'serial' => (new ProductSerialResource($this->loadRelations($productSerial)))->toArray(request()),
                'timeline' => StockMovementLotTraceResource::collection($timeline)->toArray(request()),
            ],
        ]);
    }

    private function loadRelations(ProductSerial $serial): ProductSerial
    {
        return $serial->load(['branch:id,name', 'product:id,code,name,tracking_mode', 'warehouse:id,code,name', 'lot:id,ulid,lot_number,expiry_date']);
    }

    private function present(ProductSerial $serial): JsonResponse
    {
        return (new ProductSerialResource($this->loadRelations($serial)))->response();
    }
}
