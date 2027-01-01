<?php

namespace App\Actions\PurchaseRfqs;

use App\Exceptions\ApiErrorException;
use App\Models\PurchaseRfq;
use App\Support\Database\TransactionRetrier;

/**
 * Batalkan RFQ pada status draft, sent, atau evaluating.
 */
class CancelPurchaseRfqAction
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function execute(PurchaseRfq $purchaseRfq, array $payload, ?int $userId = null): PurchaseRfq
    {
        return TransactionRetrier::run(function () use ($purchaseRfq, $payload, $userId): PurchaseRfq {
            /** @var PurchaseRfq $locked */
            $locked = PurchaseRfq::query()->whereKey($purchaseRfq->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [
                PurchaseRfq::STATUS_DRAFT,
                PurchaseRfq::STATUS_SENT,
                PurchaseRfq::STATUS_EVALUATING,
            ], true)) {
                throw ApiErrorException::translated(422, 'purchase_rfq.not_cancellable', 'purchase_rfq.not_cancellable');
            }

            $locked->update([
                'status' => PurchaseRfq::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancellation_reason' => (string) $payload['reason'],
                'updated_by' => $userId,
            ]);

            return $locked->refresh();
        });
    }
}
