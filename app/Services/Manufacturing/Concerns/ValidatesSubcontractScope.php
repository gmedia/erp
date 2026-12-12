<?php

namespace App\Services\Manufacturing\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\Warehouse;
use App\Models\WarehouseBin;

/**
 * Lookup cakupan bersama validator subkontrak (T6B, #1343/#1344).
 *
 * Aturan kepemilikan produk/gudang/bin/lot tidak diduplikasi antar validator; setiap kegagalan
 * diserahkan ke {@see self::fail()} milik pemakai agar pesan 422 tetap seragam per konteks
 * (komponen vs penerimaan barang jadi) tanpa mengubah kontrak respons.
 */
trait ValidatesSubcontractScope
{
    private function assertProductInCompany(int $productId, int $companyId): Product
    {
        $product = Product::query()->with('branch:id,company_id')->find($productId);

        if ($product === null || $product->type === 'service') {
            $this->fail();
        }

        if ($product->branch_id === null) {
            return $product;
        }

        $branchCompanyId = $product->branch?->company_id !== null
            ? (int) $product->branch->company_id
            : $this->defaultCompanyId();

        if ($branchCompanyId !== null && $branchCompanyId !== $companyId) {
            $this->fail();
        }

        return $product;
    }

    private function assertWarehouseInScope(int $warehouseId, int $companyId, ?int $branchId): Warehouse
    {
        $warehouse = Warehouse::query()->with('branch:id,company_id')->find($warehouseId);

        if ($warehouse === null) {
            $this->fail();
        }

        if ($branchId !== null && (int) $warehouse->branch_id !== $branchId) {
            $this->fail();
        }

        $warehouseCompanyId = $warehouse->company_id !== null
            ? (int) $warehouse->company_id
            : $this->warehouseBranchCompanyId($warehouse);

        if ($warehouseCompanyId !== null && $warehouseCompanyId !== $companyId) {
            $this->fail();
        }

        return $warehouse;
    }

    private function assertBinInWarehouse(int $warehouseBinId, Warehouse $warehouse, int $companyId): void
    {
        $bin = WarehouseBin::query()->find($warehouseBinId);

        if ($bin === null || (int) $bin->warehouse_id !== (int) $warehouse->id) {
            $this->fail();
        }

        if ((int) $bin->company_id !== $companyId) {
            $this->fail();
        }
    }

    private function assertLotInScope(
        int $productLotId,
        int $productId,
        int $warehouseId,
        int $companyId,
        ?int $branchId,
    ): ProductLot {
        $lot = ProductLot::query()->find($productLotId);

        if ($lot === null || (int) $lot->product_id !== $productId) {
            $this->fail();
        }

        if ((int) $lot->warehouse_id !== $warehouseId) {
            $this->fail();
        }

        if ($branchId !== null && (int) $lot->branch_id !== $branchId) {
            $this->fail();
        }

        if ($lot->company_id !== null && (int) $lot->company_id !== $companyId) {
            $this->fail();
        }

        return $lot;
    }

    private function warehouseBranchCompanyId(Warehouse $warehouse): ?int
    {
        if ($warehouse->branch_id === null) {
            return $this->defaultCompanyId();
        }

        $companyId = Branch::query()->whereKey((int) $warehouse->branch_id)->value('company_id');

        return $companyId !== null ? (int) $companyId : $this->defaultCompanyId();
    }

    private function defaultCompanyId(): ?int
    {
        return app(CompanyScopeResolver::class)->defaultCompanyId();
    }

    abstract private function fail(): never;
}
