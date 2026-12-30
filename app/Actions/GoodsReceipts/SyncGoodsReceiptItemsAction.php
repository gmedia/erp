<?php

namespace App\Actions\GoodsReceipts;

use App\Actions\Concerns\RecreatesItems;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\PurchaseOrderItem;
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

        // Satuan dan isinya selalu mengikuti baris PO, supaya sisa PO, tagihan, dan stok memakai ukuran yang sama.
        $orderLines = PurchaseOrderItem::query()
            ->whereIn('id', array_map(static fn (array $item): int => (int) $item['purchase_order_item_id'], $items))
            ->get(['id', 'unit_id', 'conversion_factor'])
            ->keyBy('id');

        $warehouseId = (int) $goodsReceipt->warehouse_id;
        $companyId = $goodsReceipt->company_id !== null ? (int) $goodsReceipt->company_id : null;

        $this->recreateItems($goodsReceipt->items(), $items, function (array $item) use ($products, $orderLines, $warehouseId, $companyId): array {
            $quantityReceived = $this->decimal($item['quantity_received']);
            $quantityRejected = $this->decimal($item['quantity_rejected'] ?? '0');
            $quantityAccepted = array_key_exists('quantity_accepted', $item) && $item['quantity_accepted'] !== null && $item['quantity_accepted'] !== ''
                ? $this->decimal($item['quantity_accepted'])
                : $this->maxZero(bcsub($quantityReceived, $quantityRejected, 2));

            $product = $products->get((int) $item['product_id'])
                ?? Product::query()->findOrFail((int) $item['product_id']);

            $orderLine = $orderLines->get((int) $item['purchase_order_item_id']);
            $converted = $orderLine !== null && ! $orderLine->usesStockUnit();
            $stockQuantity = $converted ? $orderLine->toStockQuantity($quantityAccepted) : $quantityAccepted;

            return [
                'purchase_order_item_id' => (int) $item['purchase_order_item_id'],
                'product_id' => (int) $item['product_id'],
                'unit_id' => $converted ? (int) $orderLine->unit_id : (int) $item['unit_id'],
                'conversion_factor' => $converted ? $orderLine->conversionFactor() : '1',
                // T5C1-PR3: bin opsional/aditif; null = posting level gudang seperti sebelumnya.
                'warehouse_bin_id' => $this->resolveBin($item, $product, $warehouseId, $companyId, $stockQuantity),
                'quantity_received' => $quantityReceived,
                'quantity_accepted' => $quantityAccepted,
                'quantity_rejected' => $quantityRejected,
                'unit_price' => $this->decimal($item['unit_price']),
                'notes' => $item['notes'] ?? null,
            ];
        });
    }

    /**
     * Kuantitas/nilai sebagai desimal eksak (skala 2) tanpa cast float: notasi ilmiah ditolak
     * oleh validasi request, sehingga BCMath tidak pernah menerima '1.0E-5' (crash PHP 8.4).
     */
    private function decimal(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }

        return bcadd((string) $value, '0', 2);
    }

    private function maxZero(string $value): string
    {
        return bccomp($value, '0', 2) < 0 ? '0.00' : $value;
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
