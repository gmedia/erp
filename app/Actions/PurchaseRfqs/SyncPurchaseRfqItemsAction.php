<?php

namespace App\Actions\PurchaseRfqs;

use App\Models\Product;
use App\Models\PurchaseRfq;
use App\Support\Accounting\BcMath;
use Illuminate\Validation\ValidationException;

/**
 * Ganti baris item RFQ. Hanya dipanggil saat RFQ masih draft (atau saat create).
 */
class SyncPurchaseRfqItemsAction
{
    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    public function execute(PurchaseRfq $purchaseRfq, array $items): void
    {
        $purchaseRfq->items()->delete();

        foreach (array_values($items) as $index => $item) {
            $productId = isset($item['product_id'])
                ? (int) $item['product_id']
                : null;
            $unitId = isset($item['unit_id'])
                ? (int) $item['unit_id']
                : null;

            $description = trim((string) ($item['description'] ?? ''));

            if ($description === '' && $productId !== null) {
                $description = (string) (Product::query()->whereKey($productId)->value('name') ?? '');
            }

            if ($description === '') {
                throw ValidationException::withMessages([
                    "items.{$index}.description" => __('purchase_rfq.item_description_required'),
                ]);
            }

            $quantity = BcMath::normalizeDecimalString($item['quantity'] ?? null);

            if ($quantity === null || bccomp($quantity, '0', 4) <= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => __('purchase_rfq.invalid_quantity'),
                ]);
            }

            $targetUnitPrice = null;

            if (($item['target_unit_price'] ?? null) !== null && $item['target_unit_price'] !== '') {
                $targetUnitPrice = BcMath::normalizeDecimalString($item['target_unit_price']);

                if ($targetUnitPrice === null || bccomp($targetUnitPrice, '0', 4) < 0) {
                    throw ValidationException::withMessages([
                        "items.{$index}.target_unit_price" => __('purchase_rfq.invalid_unit_price'),
                    ]);
                }
            }

            $purchaseRfq->items()->create([
                'product_id' => $productId,
                'unit_id' => $unitId,
                'description' => $description,
                'quantity' => $quantity,
                'target_unit_price' => $targetUnitPrice,
                'notes' => $item['notes'] ?? null,
            ]);
        }
    }
}
