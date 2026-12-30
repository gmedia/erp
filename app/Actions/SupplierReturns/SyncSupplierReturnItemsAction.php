<?php

namespace App\Actions\SupplierReturns;

use App\Actions\Concerns\RecreatesItems;
use App\Models\GoodsReceiptItem;
use App\Models\SupplierReturn;

class SyncSupplierReturnItemsAction
{
    use RecreatesItems;

    public function execute(SupplierReturn $supplierReturn, array $items): void
    {
        // Satuan retur mengikuti baris penerimaan yang diretur.
        $receiptLines = GoodsReceiptItem::query()
            ->whereIn('id', array_map(static fn (array $item): int => (int) $item['goods_receipt_item_id'], $items))
            ->get(['id', 'unit_id', 'conversion_factor'])
            ->keyBy('id');

        $this->recreateItems($supplierReturn->items(), $items, static function (array $item) use ($receiptLines): array {
            $receiptLine = $receiptLines->get((int) $item['goods_receipt_item_id']);
            $converted = $receiptLine !== null && ! $receiptLine->usesStockUnit();
            $unitId = array_key_exists('unit_id', $item) && $item['unit_id'] !== null && $item['unit_id'] !== ''
                ? (int) $item['unit_id']
                : null;

            return [
                'goods_receipt_item_id' => (int) $item['goods_receipt_item_id'],
                'product_id' => (int) $item['product_id'],
                'unit_id' => $converted ? (int) $receiptLine->unit_id : $unitId,
                'conversion_factor' => $converted ? $receiptLine->conversionFactor() : '1',
                'quantity_returned' => (float) $item['quantity_returned'],
                'unit_price' => (float) $item['unit_price'],
                'notes' => $item['notes'] ?? null,
            ];
        });
    }
}
