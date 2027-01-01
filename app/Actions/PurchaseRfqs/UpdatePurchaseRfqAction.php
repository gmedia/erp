<?php

namespace App\Actions\PurchaseRfqs;

use App\Exceptions\ApiErrorException;
use App\Models\PurchaseRfq;
use App\Support\Database\TransactionRetrier;

/**
 * Perbarui RFQ draft, termasuk mengganti item dan pemasok bila dikirim.
 */
class UpdatePurchaseRfqAction
{
    public function __construct(
        private readonly SyncPurchaseRfqItemsAction $items,
        private readonly SyncPurchaseRfqSuppliersAction $suppliers,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>|null  $items
     * @param  array<int, array<string, mixed>>|null  $suppliers
     */
    public function execute(PurchaseRfq $purchaseRfq, array $attributes, ?array $items, ?array $suppliers): PurchaseRfq
    {
        return TransactionRetrier::run(function () use ($purchaseRfq, $attributes, $items, $suppliers): PurchaseRfq {
            /** @var PurchaseRfq $locked */
            $locked = PurchaseRfq::query()->whereKey($purchaseRfq->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== PurchaseRfq::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'purchase_rfq.not_draft', 'purchase_rfq.not_draft');
            }

            if (array_key_exists('currency_code', $attributes) && $attributes['currency_code'] !== null) {
                $attributes['currency_code'] = strtoupper((string) $attributes['currency_code']);
            }

            $locked->update($attributes);

            if ($items !== null) {
                $this->items->execute($locked, $items);
            }

            if ($suppliers !== null) {
                $this->suppliers->execute($locked, $suppliers);
            }

            return $locked->refresh();
        });
    }
}
