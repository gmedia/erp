<?php

namespace App\Actions\PurchaseRfqs;

use App\Exceptions\ApiErrorException;
use App\Models\PurchaseRfq;
use App\Support\Database\TransactionRetrier;

/**
 * Kirim RFQ ke pemasok: draft -> sent, minimal 1 item dan 1 pemasok.
 */
class SendPurchaseRfqAction
{
    public function execute(PurchaseRfq $purchaseRfq, ?int $userId = null): PurchaseRfq
    {
        return TransactionRetrier::run(function () use ($purchaseRfq, $userId): PurchaseRfq {
            /** @var PurchaseRfq $locked */
            $locked = PurchaseRfq::query()->whereKey($purchaseRfq->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== PurchaseRfq::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'purchase_rfq.invalid_status', 'purchase_rfq.invalid_status');
            }

            if ($locked->items()->count() < 1 || $locked->suppliers()->count() < 1) {
                throw ApiErrorException::translated(422, 'purchase_rfq.incomplete', 'purchase_rfq.incomplete');
            }

            $locked->suppliers()->whereNull('invited_at')->update(['invited_at' => now()]);
            $locked->update([
                'status' => PurchaseRfq::STATUS_SENT,
                'sent_at' => now(),
                'updated_by' => $userId,
            ]);

            return $locked->refresh();
        });
    }
}
