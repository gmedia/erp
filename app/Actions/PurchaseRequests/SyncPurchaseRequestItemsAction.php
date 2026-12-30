<?php

namespace App\Actions\PurchaseRequests;

use App\Actions\Concerns\RecreatesItems;
use App\Actions\Concerns\RoundsLineAmounts;
use App\Models\PurchaseRequest;
use App\Services\Inventory\ProductUnitFactorResolver;

class SyncPurchaseRequestItemsAction
{
    use RecreatesItems;
    use RoundsLineAmounts;

    public function __construct(
        private readonly ProductUnitFactorResolver $unitFactors,
    ) {}

    public function execute(PurchaseRequest $purchaseRequest, array $items): void
    {
        $factors = $this->unitFactors->forItems($items);

        $normalized = $this->recreateItems($purchaseRequest->items(), $items, function (array $item, int|string $index) use ($factors): array {
            $estimatedUnitPrice = $item['estimated_unit_price'] ?? null;
            $quantity = (float) $item['quantity'];

            return [
                'product_id' => (int) $item['product_id'],
                'unit_id' => (int) $item['unit_id'],
                'conversion_factor' => $factors[$index],
                'quantity' => $quantity,
                'quantity_ordered' => 0,
                'estimated_unit_price' => $estimatedUnitPrice,
                'estimated_total' => $estimatedUnitPrice !== null
                    ? $this->roundLineAmount($quantity * (float) $estimatedUnitPrice)
                    : null,
                'notes' => $item['notes'] ?? null,
            ];
        });

        $estimatedAmount = $this->sumRoundedLineAmounts(array_map(
            static fn (array $row): float => (float) ($row['estimated_total'] ?? 0),
            $normalized,
        ));

        $purchaseRequest->update(['estimated_amount' => (string) $estimatedAmount]);
    }
}
