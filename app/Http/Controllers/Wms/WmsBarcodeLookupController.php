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
use App\Models\WarehouseBin;
use App\Services\Wms\Gs1BarcodeParser;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Pencarian barcode untuk aplikasi mobile gudang (T2B-PR3, #1014; GS1-128 T7C-PR3 #1583).
 *
 * Urutan resolusi: serial -> lot -> produk -> bin. Semua hasil dibatasi cabang user (404/tidak
 * ditemukan untuk cabang lain). Akses membutuhkan salah satu permission WMS/inventori.
 *
 * Barcode GS1-128 (`]C1`, FNC1, atau HRI ber-tanda kurung) diparse lebih dulu; metadata hasil
 * parse dikembalikan di `data.gs1` dan dipakai untuk mencocokkan produk berdasarkan GTIN-14 /
 * EAN-13 serta lot/serial berdasarkan `(10)`/`(21)`. Barcode biasa (SKU/lot/bin) tetap berjalan
 * dengan perilaku lama.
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
            'code' => ['required', 'string', 'max:255'],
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
        $gs1 = Gs1BarcodeParser::tryParse($code);

        if ($gs1 !== null) {
            $gs1Product = $this->findProductByGs1($gs1, $scopedBranchId, $companyId);
            $gs1ProductId = $gs1Product?->id;

            if (is_string($gs1['serial_number'] ?? null)) {
                $serial = $this->findSerial($gs1['serial_number'], $scopedBranchId, $warehouseId, $companyId, $gs1ProductId);

                if ($serial !== null) {
                    return $this->serialResponse($request, $code, $serial, $gs1);
                }
            }

            if (is_string($gs1['lot_number'] ?? null)) {
                $lots = $this->findLots($gs1['lot_number'], $scopedBranchId, $warehouseId, $companyId, $gs1ProductId);

                if ($lots->isNotEmpty()) {
                    return $this->lotResponse($request, $code, $lots, $gs1);
                }
            }

            if ($gs1Product !== null) {
                return $this->productResponse($request, $code, $gs1Product, $scopedBranchId, $warehouseId, $companyId, $gs1);
            }
        }

        if (($serial = $this->findSerial($code, $scopedBranchId, $warehouseId, $companyId)) !== null) {
            return $this->serialResponse($request, $code, $serial, null);
        }

        $lots = $this->findLots($code, $scopedBranchId, $warehouseId, $companyId);

        if ($lots->isNotEmpty()) {
            return $this->lotResponse($request, $code, $lots, null);
        }

        $product = $this->findProduct($code, $scopedBranchId, $companyId);

        if ($product !== null) {
            return $this->productResponse($request, $code, $product, $scopedBranchId, $warehouseId, $companyId, null);
        }

        $bin = $this->findBin($code, $scopedBranchId, $warehouseId, $companyId);

        if ($bin !== null) {
            return response()->json(['data' => [
                'match_type' => 'bin',
                'code' => $code,
                'bin' => $this->binPayload($bin),
                'gs1' => null,
            ]]);
        }

        throw ApiErrorException::translated(404, 'wms.barcode_not_found', 'wms.barcode_not_found', ['code' => $code]);
    }

    /**
     * @param  array<string, mixed>|null  $gs1
     */
    private function serialResponse(Request $request, string $code, ProductSerial $serial, ?array $gs1): JsonResponse
    {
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
            'gs1' => $gs1,
        ]]);
    }

    /**
     * @param  Collection<int, ProductLot>  $lots
     * @param  array<string, mixed>|null  $gs1
     */
    private function lotResponse(Request $request, string $code, Collection $lots, ?array $gs1): JsonResponse
    {
        return response()->json(['data' => [
            'match_type' => 'lot',
            'code' => $code,
            'lots' => ProductLotResource::collection($lots)->toArray($request),
            'product' => $this->productPayload($lots->first()->product),
            'gs1' => $gs1,
        ]]);
    }

    /**
     * @param  array<string, mixed>|null  $gs1
     */
    private function productResponse(
        Request $request,
        string $code,
        Product $product,
        ?int $scopedBranchId,
        ?int $warehouseId,
        int $companyId,
        ?array $gs1,
    ): JsonResponse {
        return response()->json(['data' => [
            'match_type' => 'product',
            'code' => $code,
            'product' => $this->productPayload($product),
            'available_lots' => ProductLotResource::collection(
                $this->availableLotsFor($product, $scopedBranchId, $warehouseId, $companyId),
            )->toArray($request),
            'gs1' => $gs1,
        ]]);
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

    private function findSerial(
        string $code,
        ?int $branchId,
        ?int $warehouseId,
        ?int $companyId,
        ?int $productId = null,
    ): ?ProductSerial {
        return ProductSerial::query()
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->with(['branch:id,name', 'product:id,code,name,tracking_mode,picking_strategy,shelf_life_days', 'warehouse:id,code,name', 'lot:id,ulid,lot_number,expiry_date'])
            ->where('serial_number', $code)
            ->when($productId !== null, fn ($q) => $q->where('product_id', $productId))
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->when($warehouseId !== null, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->orderBy('id')
            ->first();
    }

    /**
     * @return Collection<int, ProductLot>
     */
    private function findLots(
        string $code,
        ?int $branchId,
        ?int $warehouseId,
        ?int $companyId,
        ?int $productId = null,
    ): Collection {
        return ProductLot::query()
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->with(['branch:id,name', 'product:id,code,name,tracking_mode,picking_strategy,shelf_life_days', 'warehouse:id,code,name'])
            ->withCount('serials')
            ->where('lot_number', $code)
            ->when($productId !== null, fn ($q) => $q->where('product_id', $productId))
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
     * Cocokkan produk berdasarkan GTIN-14 hasil parse atau EAN-13 (GTIN-14 berawalan 0).
     *
     * @param  array<string, mixed>  $gs1
     */
    private function findProductByGs1(array $gs1, ?int $branchId, ?int $companyId): ?Product
    {
        $candidates = array_values(array_unique(array_filter(
            [$gs1['gtin'] ?? null, $gs1['gtin_13'] ?? null],
            fn (mixed $value): bool => is_string($value) && $value !== '',
        )));

        if ($candidates === []) {
            return null;
        }

        return Product::query()
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->whereIn('code', $candidates)
            ->when($branchId !== null, fn ($q) => $q->where(fn ($sub) => $sub
                ->whereNull('branch_id')
                ->orWhere('branch_id', $branchId)))
            ->first();
    }

    /**
     * Bin gudang berdasarkan barcode atau kode (aditif; produk tetap diprioritaskan di atas bin).
     */
    private function findBin(string $code, ?int $branchId, ?int $warehouseId, ?int $companyId): ?WarehouseBin
    {
        return WarehouseBin::query()
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->with(['warehouse:id,ulid,code,name,branch_id', 'zone:id,ulid,code,name'])
            ->where(fn ($q) => $q->where('barcode', $code)->orWhere('code', $code))
            ->when($branchId !== null, fn ($q) => $q->whereHas('warehouse', fn ($w) => $w->where('branch_id', $branchId)))
            ->when($warehouseId !== null, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->orderBy('id')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function binPayload(WarehouseBin $bin): array
    {
        return [
            'id' => $bin->id,
            'ulid' => $bin->ulid,
            'code' => $bin->code,
            'barcode' => $bin->barcode,
            'warehouse_id' => $bin->warehouse_id,
            'warehouse_zone_id' => $bin->warehouse_zone_id,
            'warehouse_rack_id' => $bin->warehouse_rack_id,
            'bin_type' => $bin->bin_type,
            'is_pickable' => $bin->is_pickable,
            'is_putaway_allowed' => $bin->is_putaway_allowed,
            'is_active' => $bin->is_active,
            'warehouse' => [
                'id' => $bin->warehouse->id,
                'ulid' => $bin->warehouse->ulid,
                'code' => $bin->warehouse->code,
                'name' => $bin->warehouse->name,
                'branch_id' => $bin->warehouse->branch_id,
            ],
            'zone' => [
                'id' => $bin->zone->id,
                'ulid' => $bin->zone->ulid,
                'code' => $bin->zone->code,
                'name' => $bin->zone->name,
            ],
        ];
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
