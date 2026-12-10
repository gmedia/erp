<?php

namespace App\Actions\GoodsReceipts;

use App\Actions\Concerns\RecreatesItems;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Services\Wms\BinAllocationService;

class SyncGoodsReceiptItemsAction
{
    use RecreatesItems;

    public function __construct(
        private readonly BinAllocationService $bins,
    ) {}

    public function execute(GoodsReceipt $goodsReceipt, array $items): void
    {
        $products = Product::query()
            ->whereIn('id', array_map(static fn (array $item): int => (int) $item['product_id'], $items))
            ->get()
            ->keyBy('id');

        $warehouseId = (int) $goodsReceipt->warehouse_id;
        $companyId = $goodsReceipt->company_id !== null ? (int) $goodsReceipt->company_id : null;

        $this->recreateItems($goodsReceipt->items(), $items, function (array $item) use ($products, $warehouseId, $companyId): array {
            $quantityReceived = (float) $item['quantity_received'];
            $quantityRejected = (float) ($item['quantity_rejected'] ?? 0);
            $quantityAccepted = array_key_exists('quantity_accepted', $item)
                ? (float) $item['quantity_accepted']
                : max(0, $quantityReceived - $quantityRejected);

            $product = $products->get((int) $item['product_id'])
                ?? Product::query()->findOrFail((int) $item['product_id']);

            return [
                'purchase_order_item_id' => (int) $item['purchase_order_item_id'],
                'product_id' => (int) $item['product_id'],
                'unit_id' => (int) $item['unit_id'],
                // T5C1-PR3: bin opsional/aditif; null = posting level gudang seperti sebelumnya.
                'warehouse_bin_id' => $this->resolveBin($item, $product, $warehouseId, $companyId, (string) $quantityAccepted),
                'quantity_received' => $quantityReceived,
                'quantity_accepted' => $quantityAccepted,
                'quantity_rejected' => $quantityRejected,
                'unit_price' => (float) $item['unit_price'],
                'notes' => $item['notes'] ?? null,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function resolveBin(
        array $item,
        Product $product,
        int $warehouseId,
        ?int $companyId,
        string $quantity,
    ): ?int {
        $binId = isset($item['warehouse_bin_id']) && $item['warehouse_bin_id'] !== ''
            ? (int) $item['warehouse_bin_id']
            : null;
        $autoAllocate = (bool) ($item['auto_allocate_bin'] ?? false);

        if ($binId === null && ! $autoAllocate) {
            return null;
        }

        return $this->bins->resolvePutawayBin(
            warehouseId: $warehouseId,
            companyId: $companyId,
            product: $product,
            quantity: $quantity,
            binId: $binId,
            autoAllocate: $autoAllocate,
        );
    }
}
