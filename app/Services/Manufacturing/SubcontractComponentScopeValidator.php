<?php

namespace App\Services\Manufacturing;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\SubcontractOrder;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use Illuminate\Validation\ValidationException;

/**
 * Validasi cakupan komponen subkontrak (T6B-PR5, #1343).
 *
 * Semua kegagalan memakai pesan generik 422 yang sama agar id milik perusahaan/cabang lain tidak
 * membocorkan keberadaannya (anti-oracle). Dipakai FormRequest (sebelum transaksi) dan Action
 * (di bawah kunci baris) supaya kontraknya tetap terjaga walau Action dipanggil internal.
 */
class SubcontractComponentScopeValidator
{
    /**
     * @param  array<int, array<string, mixed>>  $components
     * @return list<array{product_id: int, warehouse_id: int, warehouse_bin_id: int|null, product_lot_id: int|null, quantity: string, unit_cost: string, notes: string|null}>
     */
    public function validate(SubcontractOrder $order, array $components): array
    {
        $companyId = (int) $order->company_id;
        $branchId = $order->branch_id !== null ? (int) $order->branch_id : null;
        $normalized = [];

        foreach ($components as $component) {
            $productId = (int) ($component['product_id'] ?? 0);
            $warehouseId = (int) ($component['warehouse_id'] ?? 0);
            $warehouseBinId = isset($component['warehouse_bin_id'])
                ? (int) $component['warehouse_bin_id']
                : null;
            $productLotId = isset($component['product_lot_id'])
                ? (int) $component['product_lot_id']
                : null;
            $quantity = is_string($component['quantity'] ?? null) ? $component['quantity'] : (string) ($component['quantity'] ?? '');

            $this->assertProductInCompany($productId, $companyId);
            $warehouse = $this->assertWarehouseInScope($warehouseId, $companyId, $branchId);

            if ($warehouseBinId !== null) {
                $this->assertBinInWarehouse($warehouseBinId, $warehouse, $companyId);
            }

            if ($productLotId !== null) {
                $this->assertLotInScope($productLotId, $productId, $warehouseId, $companyId, $branchId);
            }

            if (bccomp($quantity, '0', 4) <= 0) {
                $this->fail();
            }

            $normalized[] = [
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'warehouse_bin_id' => $warehouseBinId,
                'product_lot_id' => $productLotId,
                'quantity' => $quantity,
                'unit_cost' => is_string($component['unit_cost'] ?? null) && $component['unit_cost'] !== ''
                    ? $component['unit_cost']
                    : '0',
                'notes' => isset($component['notes']) && is_string($component['notes']) ? $component['notes'] : null,
            ];
        }

        if ($normalized === []) {
            $this->fail();
        }

        // Urutan deterministik mencegah deadlock saat dua pengeluaran bersamaan menyentuh scope yang sama.
        usort($normalized, static fn (array $a, array $b): int => [$a['warehouse_id'], $a['product_id']] <=> [$b['warehouse_id'], $b['product_id']]);

        return $normalized;
    }

    private function assertProductInCompany(int $productId, int $companyId): void
    {
        $product = Product::query()->with('branch:id,company_id')->find($productId);

        if ($product === null || $product->type === 'service') {
            $this->fail();
        }

        if ($product->branch_id === null) {
            return;
        }

        $branchCompanyId = $product->branch?->company_id !== null
            ? (int) $product->branch->company_id
            : $this->defaultCompanyId();

        if ($branchCompanyId !== null && $branchCompanyId !== $companyId) {
            $this->fail();
        }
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

    private function assertLotInScope(int $productLotId, int $productId, int $warehouseId, int $companyId, ?int $branchId): void
    {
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

    private function fail(): never
    {
        throw ValidationException::withMessages([
            'components' => [__('manufacturing.subcontract_component_invalid')],
        ])->status(422);
    }
}
