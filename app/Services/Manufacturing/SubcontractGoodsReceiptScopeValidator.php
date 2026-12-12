<?php

namespace App\Services\Manufacturing;

use App\Exceptions\ApiErrorException;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\SubcontractOrder;
use App\Models\SubcontractOrderItem;
use App\Services\Manufacturing\Concerns\ValidatesSubcontractScope;

/**
 * Validasi cakupan penerimaan barang jadi subkontrak (T6B-PR6, #1344).
 *
 * Semua kegagalan cakupan memakai 422 generik yang sama agar id milik perusahaan/cabang lain tidak
 * membocorkan keberadaannya (anti-oracle). Dipanggil Action di bawah kunci baris order supaya
 * kuantitas sisa dan kepemilikan produk/gudang/lot/bin tetap konsisten saat konkurensi.
 */
class SubcontractGoodsReceiptScopeValidator
{
    use ValidatesSubcontractScope;

    /**
     * @param  array<string, mixed>  $data
     * @return array{
     *     warehouse_id: int,
     *     warehouse_bin_id: int|null,
     *     conversion_cost: string,
     *     received_at: string,
     *     items: list<array{
     *         order_item: SubcontractOrderItem,
     *         product: Product,
     *         product_lot: ProductLot|null,
     *         received_qty: string,
     *         scrap_qty: string,
     *         unit_cost: string
     *     }>
     * }
     */
    public function validate(SubcontractOrder $order, array $data): array
    {
        $companyId = (int) $order->company_id;
        $branchId = $order->branch_id !== null ? (int) $order->branch_id : null;

        $warehouseId = (int) ($data['warehouse_id'] ?? 0);
        $warehouse = $this->assertWarehouseInScope($warehouseId, $companyId, $branchId);
        $warehouseBinId = isset($data['warehouse_bin_id']) ? (int) $data['warehouse_bin_id'] : null;

        if ($warehouseBinId !== null) {
            $this->assertBinInWarehouse($warehouseBinId, $warehouse, $companyId);
        }

        /** @var array<int, SubcontractOrderItem> $orderItems */
        $orderItems = $order->items()->get()->keyBy('id')->all();
        $seen = [];
        $items = [];

        foreach ($data['items'] as $line) {
            $orderItemId = (int) ($line['subcontract_order_item_id'] ?? 0);

            if ($orderItemId <= 0 || isset($seen[$orderItemId])) {
                $this->fail();
            }

            $seen[$orderItemId] = true;
            $orderItem = $orderItems[$orderItemId] ?? null;

            if (! $orderItem instanceof SubcontractOrderItem) {
                $this->fail();
            }

            $productId = (int) ($line['product_id'] ?? 0);

            if ($productId !== (int) $orderItem->product_id) {
                $this->fail();
            }

            $received = $this->decimal($line['received_qty'] ?? '0');
            $scrap = $this->decimal($line['scrap_qty'] ?? '0');
            $unitCost = $this->decimal($line['unit_cost'] ?? '0');
            $total = bcadd($received, $scrap, 4);

            if (bccomp($received, '0', 4) < 0 || bccomp($scrap, '0', 4) < 0 || bccomp($total, '0', 4) <= 0) {
                $this->fail();
            }

            if (bccomp($total, $orderItem->quantityRemaining(), 4) > 0) {
                throw ApiErrorException::translated(
                    422,
                    'manufacturing.subcontract_receipt_quantity_exceeded',
                    'manufacturing.subcontract_receipt_quantity_exceeded',
                );
            }

            $product = $this->assertProductInCompany($productId, $companyId);
            $productLotId = isset($line['product_lot_id']) ? (int) $line['product_lot_id'] : null;

            $items[] = [
                'order_item' => $orderItem,
                'product' => $product,
                'product_lot' => $productLotId !== null
                    ? $this->assertLotInScope($productLotId, $productId, $warehouseId, $companyId, $branchId)
                    : null,
                'received_qty' => $received,
                'scrap_qty' => $scrap,
                'unit_cost' => $unitCost,
            ];
        }

        if ($items === []) {
            $this->fail();
        }

        // Urutan deterministik mencegah deadlock saat dua penerimaan menyentuh scope yang sama.
        usort($items, static fn (array $a, array $b): int => $a['order_item']->id <=> $b['order_item']->id);

        return [
            'warehouse_id' => $warehouseId,
            'warehouse_bin_id' => $warehouseBinId,
            'conversion_cost' => $this->decimal($data['conversion_cost'] ?? '0'),
            'received_at' => is_string($data['received_at'] ?? null) ? $data['received_at'] : now()->toDateString(),
            'items' => $items,
        ];
    }

    private function decimal(mixed $value): string
    {
        return is_string($value) && $value !== '' ? $value : '0';
    }

    private function fail(): never
    {
        throw ApiErrorException::translated(
            422,
            'manufacturing.subcontract_receipt_item_invalid',
            'manufacturing.subcontract_receipt_item_invalid',
        );
    }
}
