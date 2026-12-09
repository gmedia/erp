<?php

namespace App\Http\Controllers\Wms;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Wms\Concerns\ResolvesWmsScope;
use App\Http\Resources\Wms\ProductLotResource;
use App\Http\Resources\Wms\ProductSerialResource;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Pencarian barcode untuk aplikasi mobile gudang (T2B-PR3, #1014).
 *
 * Urutan resolusi: serial -> lot -> produk. Semua hasil dibatasi cabang user (404/tidak ditemukan
 * untuk cabang lain). Akses membutuhkan salah satu permission WMS/inventori.
 */
class WmsBarcodeLookupController extends Controller
{
    use ResolvesWmsScope;

    private const ALLOWED_PERMISSIONS = [
        'product_lot',
        'product_serial',
        'stock_monitor',
        'goods_receipt',
        'delivery_order',
    ];

    private const MAX_AVAILABLE_LOTS = 20;

    public function lookup(Request $request): JsonResponse
    {
        $this->abortUnlessWmsPermission($request);

        // Cabang gudang diperiksa sebelum validasi (404 seragam), hanya untuk ID positif.
        $this->ensureWarehouseIdInScope($request->input('warehouse_id'));
        $this->abortUnlessWarehouseInCompanyScope($request, $request->input('warehouse_id'));
        $companyId = $this->activeCompanyId($request);

        $validator = Validator::make($request->all(), [
            'code' => ['required', 'string', 'max:120'],
            'warehouse_id' => ['bail', 'nullable', $this->positiveIntRule(), 'exists:warehouses,id'],
        ]);

        $validator->after(function ($v) use ($request): void {
            if (! $v->errors()->has('code') && $this->stringParam($request, 'code') === '') {
                $v->errors()->add('code', __('wms.barcode_code_required'));
            }
        });

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $code = $this->stringParam($request, 'code');
        $warehouseId = $this->parsePositiveId($request->input('warehouse_id'));
        $scopedBranchId = $this->resolveBranchScope(null);

        if (($serial = $this->findSerial($code, $scopedBranchId, $warehouseId, $companyId)) !== null) {
            return response()->json(['data' => [
                'match_type' => 'serial',
                'code' => $code,
                'serial' => (new ProductSerialResource($serial))->toArray($request),
                'product' => $this->productPayload($serial->product),
                'lot' => $serial->lot === null ? null : [
                    'id' => $serial->lot->id,
                    'ulid' => $serial->lot->ulid,
                    'lot_number' => $serial->lot->lot_number,
                    'expiry_date' => $serial->lot->expiry_date?->toDateString(),
                ],
            ]]);
        }

        $lots = $this->findLots($code, $scopedBranchId, $warehouseId, $companyId);

        if ($lots->isNotEmpty()) {
            return response()->json(['data' => [
                'match_type' => 'lot',
                'code' => $code,
                'lots' => ProductLotResource::collection($lots)->toArray($request),
                'product' => $this->productPayload($lots->first()->product),
            ]]);
        }

        $product = $this->findProduct($code, $scopedBranchId, $companyId);

        if ($product !== null) {
            return response()->json(['data' => [
                'match_type' => 'product',
                'code' => $code,
                'product' => $this->productPayload($product),
                'available_lots' => ProductLotResource::collection(
                    $this->availableLotsFor($product, $scopedBranchId, $warehouseId, $companyId),
                )->toArray($request),
            ]]);
        }

        throw ApiErrorException::translated(404, 'wms.barcode_not_found', 'wms.barcode_not_found', ['code' => $code]);
    }

    /**
     * Otorisasi: user terautentikasi wajib memiliki salah satu permission WMS/inventori (403 bila tidak).
     */
    private function abortUnlessWmsPermission(Request $request): void
    {
        $employee = $request->user()?->employee;

        foreach (self::ALLOWED_PERMISSIONS as $permission) {
            if ($employee !== null && $employee->hasPermission($permission)) {
                return;
            }
        }

        throw ApiErrorException::translated(403, 'permission.denied', 'You do not have permission to perform this action.');
    }

    private function findSerial(string $code, ?int $branchId, ?int $warehouseId, ?int $companyId): ?ProductSerial
    {
        return ProductSerial::query()
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->with(['branch:id,name', 'product:id,code,name,tracking_mode,picking_strategy,shelf_life_days', 'warehouse:id,code,name', 'lot:id,ulid,lot_number,expiry_date'])
            ->where('serial_number', $code)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->when($warehouseId !== null, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->orderBy('id')
            ->first();
    }

    /**
     * @return Collection<int, ProductLot>
     */
    private function findLots(string $code, ?int $branchId, ?int $warehouseId, ?int $companyId): Collection
    {
        return ProductLot::query()
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->with(['branch:id,name', 'product:id,code,name,tracking_mode,picking_strategy,shelf_life_days', 'warehouse:id,code,name'])
            ->withCount('serials')
            ->where('lot_number', $code)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->when($warehouseId !== null, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * Produk global (tanpa cabang) atau milik cabang user, selalu dalam perusahaan aktif (#1181):
     * `branch_id` NULL tidak lagi membuka produk perusahaan lain. Produk cabang lain tidak ditemukan.
     */
    private function findProduct(string $code, ?int $branchId, ?int $companyId): ?Product
    {
        return Product::query()
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->where('code', $code)
            ->when($branchId !== null, fn ($q) => $q->where(fn ($sub) => $sub
                ->whereNull('branch_id')
                ->orWhere('branch_id', $branchId)))
            ->first();
    }

    /**
     * Lot tersedia (stok > reserved) untuk produk, FEFO bila `picking_strategy` = fefo, FIFO lainnya.
     *
     * @return Collection<int, ProductLot>
     */
    private function availableLotsFor(Product $product, ?int $branchId, ?int $warehouseId, ?int $companyId): Collection
    {
        $query = ProductLot::query()
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->with(['branch:id,name', 'product:id,code,name,tracking_mode,picking_strategy', 'warehouse:id,code,name'])
            ->withCount('serials')
            ->where('product_id', $product->id)
            ->where('status', ProductLot::STATUS_ACTIVE)
            ->whereColumn('qty_on_hand', '>', 'qty_reserved')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->when($warehouseId !== null, fn ($q) => $q->where('warehouse_id', $warehouseId));

        if ($product->picking_strategy === Product::PICKING_FEFO) {
            $query->orderByRaw('expiry_date IS NULL')->orderBy('expiry_date');
        } else {
            $query->orderBy('created_at');
        }

        return $query->orderBy('id')->limit(self::MAX_AVAILABLE_LOTS)->get();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function productPayload(?Product $product): ?array
    {
        if ($product === null) {
            return null;
        }

        return [
            'id' => $product->id,
            'code' => $product->code,
            'name' => $product->name,
            'tracking_mode' => $product->tracking_mode,
            'picking_strategy' => $product->picking_strategy,
            'shelf_life_days' => $product->shelf_life_days,
        ];
    }
}
