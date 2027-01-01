<?php

namespace App\Actions\PurchaseRfqs;

use App\Models\PurchaseRfq;
use App\Support\Database\TransactionRetrier;

/**
 * Buat RFQ draft beserta item dan pemasok yang diundang.
 */
class CreatePurchaseRfqAction
{
    public function __construct(
        private readonly GeneratePurchaseRfqNumberAction $numbers,
        private readonly SyncPurchaseRfqItemsAction $items,
        private readonly SyncPurchaseRfqSuppliersAction $suppliers,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>|null  $items
     * @param  array<int, array<string, mixed>>|null  $suppliers
     */
    public function execute(array $attributes, ?array $items, ?array $suppliers): PurchaseRfq
    {
        return TransactionRetrier::run(function () use ($attributes, $items, $suppliers): PurchaseRfq {
            $companyId = (int) $attributes['company_id'];

            if (empty($attributes['number'])) {
                $attributes['number'] = $this->numbers->execute($companyId);
            }

            $attributes['currency_code'] = strtoupper((string) ($attributes['currency_code'] ?? 'IDR'));
            $attributes['status'] = PurchaseRfq::STATUS_DRAFT;

            $purchaseRfq = PurchaseRfq::query()->create($attributes);

            if ($items !== null) {
                $this->items->execute($purchaseRfq, $items);
            }

            if ($suppliers !== null) {
                $this->suppliers->execute($purchaseRfq, $suppliers);
            }

            return $purchaseRfq->refresh();
        });
    }
}
