<?php

namespace App\Http\Controllers\Wms;

use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Wms\Concerns\ResolvesWmsScope;
use App\Http\Requests\Wms\ProductSerialUpdateRequest;
use App\Http\Resources\Wms\ProductSerialResource;
use App\Http\Resources\Wms\StockMovementLotTraceResource;
use App\Models\ProductSerial;
use App\Support\Company\CompanyQueryScope;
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
        $filters = $this->parseListFilters($request, self::SORTABLE, self::STATUSES);
        $productId = $this->parsePositiveId($request->input('product_id'));
        $warehouseId = $this->parsePositiveId($request->input('warehouse_id'));
        $lotId = $this->parsePositiveId($request->input('product_lot_id'));

        $companyId = $this->activeCompanyId($request);

        $serials = ProductSerial::query()
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->with(['branch:id,name', 'product:id,code,name,tracking_mode', 'warehouse:id,code,name', 'lot:id,ulid,lot_number,expiry_date'])
            ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->when($filters['search'] !== '', fn ($q) => $q->where(fn ($sub) => $sub
                ->where('serial_number', 'like', $filters['term'])
                ->orWhereHas('product', fn ($p) => $p->where('code', 'like', $filters['term'])->orWhere('name', 'like', $filters['term']))))
            ->when($productId !== null, fn ($q) => $q->where('product_id', $productId))
            ->when($warehouseId !== null, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->when($lotId !== null, fn ($q) => $q->where('product_lot_id', $lotId))
            ->when($filters['status'] !== null, fn ($q) => $q->where('status', $filters['status']))
            ->orderBy($filters['sort'], $filters['direction'])
            ->orderBy('id', $filters['direction'])
            ->paginate($filters['per_page']);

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

    public function trace(Request $request, ProductSerial $productSerial): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($productSerial->branch_id, $this->resolveBranchScope(null));

        $timeline = $this->traceTimeline('product_serial_id', $productSerial->id, 'lot:id,ulid,lot_number');

        return response()->json([
            'data' => [
                'serial' => (new ProductSerialResource($this->loadRelations($productSerial)))->toArray($request),
                'timeline' => StockMovementLotTraceResource::collection($timeline)->toArray($request),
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
