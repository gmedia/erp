<?php

namespace App\Actions\PurchaseRfqs;

use App\Exceptions\ApiErrorException;
use App\Models\PurchaseRfq;
use App\Models\PurchaseRfqItem;
use App\Models\PurchaseRfqQuote;
use App\Models\PurchaseRfqSupplier;
use App\Support\Accounting\BcMath;
use App\Support\Database\TransactionRetrier;
use Illuminate\Validation\ValidationException;

/**
 * Catat atau perbarui penawaran pemasok untuk satu item RFQ.
 */
class RecordPurchaseRfqQuoteAction
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function execute(PurchaseRfq $purchaseRfq, array $payload, ?int $userId = null): PurchaseRfq
    {
        return TransactionRetrier::run(function () use ($purchaseRfq, $payload, $userId): PurchaseRfq {
            /** @var PurchaseRfq $locked */
            $locked = PurchaseRfq::query()->whereKey($purchaseRfq->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [PurchaseRfq::STATUS_SENT, PurchaseRfq::STATUS_EVALUATING], true)) {
                throw ApiErrorException::translated(422, 'purchase_rfq.invalid_status', 'purchase_rfq.invalid_status');
            }

            $supplierPivot = $this->resolveSupplier($locked, $payload);
            $item = $this->resolveItem($locked, $payload);

            $unitPrice = BcMath::normalizeDecimalString($payload['unit_price'] ?? null);

            if ($unitPrice === null || bccomp($unitPrice, '0', 4) < 0) {
                throw ValidationException::withMessages([
                    'unit_price' => __('purchase_rfq.invalid_unit_price'),
                ]);
            }

            $leadTimeDays = ($payload['lead_time_days'] ?? null) !== null && $payload['lead_time_days'] !== ''
                ? (int) $payload['lead_time_days']
                : null;

            PurchaseRfqQuote::query()->updateOrCreate(
                [
                    'purchase_rfq_supplier_id' => $supplierPivot->id,
                    'purchase_rfq_item_id' => $item->id,
                ],
                [
                    'purchase_rfq_id' => $locked->id,
                    'unit_price' => $unitPrice,
                    'lead_time_days' => $leadTimeDays,
                    'validity_date' => ($payload['validity_date'] ?? null) !== '' ? ($payload['validity_date'] ?? null) : null,
                    'notes' => $payload['notes'] ?? null,
                    'is_selected' => false,
                ],
            );

            $supplierPivot->update([
                'status' => PurchaseRfqSupplier::STATUS_QUOTED,
                'responded_at' => now(),
            ]);

            $attributes = ['updated_by' => $userId];

            if ($locked->status === PurchaseRfq::STATUS_SENT) {
                $attributes['status'] = PurchaseRfq::STATUS_EVALUATING;
            }

            $locked->update($attributes);

            return $locked->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveSupplier(PurchaseRfq $purchaseRfq, array $payload): PurchaseRfqSupplier
    {
        $query = $purchaseRfq->suppliers();

        if (($payload['purchase_rfq_supplier_id'] ?? null) !== null && $payload['purchase_rfq_supplier_id'] !== '') {
            $supplier = $query->whereKey((int) $payload['purchase_rfq_supplier_id'])->first();
        } elseif (($payload['supplier_id'] ?? null) !== null && $payload['supplier_id'] !== '') {
            $supplier = $query->where('supplier_id', (int) $payload['supplier_id'])->first();
        } else {
            $supplier = null;
        }

        if (! $supplier instanceof PurchaseRfqSupplier) {
            throw ApiErrorException::translated(
                422,
                'purchase_rfq.invalid_reference',
                'purchase_rfq.invalid_reference',
                ['attribute' => 'supplier'],
            );
        }

        return $supplier;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveItem(PurchaseRfq $purchaseRfq, array $payload): PurchaseRfqItem
    {
        $itemId = $payload['purchase_rfq_item_id'] ?? $payload['item_id'] ?? null;

        /** @var PurchaseRfqItem|null $item */
        $item = $itemId !== null && $itemId !== ''
            ? $purchaseRfq->items()->whereKey((int) $itemId)->first()
            : null;

        if ($item === null) {
            throw ApiErrorException::translated(
                422,
                'purchase_rfq.invalid_reference',
                'purchase_rfq.invalid_reference',
                ['attribute' => 'item'],
            );
        }

        return $item;
    }
}
