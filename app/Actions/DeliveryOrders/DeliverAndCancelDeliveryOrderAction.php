<?php

namespace App\Actions\DeliveryOrders;

use App\Actions\AccountingPosting\PostDeliveryOrderCogsJournalAction;
use App\Models\DeliveryOrder;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Services\StockPostingService;
use App\Support\Database\TransactionRetrier;
use Illuminate\Validation\ValidationException;

/**
 * Transisi lanjutan surat jalan (T1B-PR7):
 * - deliver: `dispatched -> delivered` (tanpa mutasi stok/jurnal baru).
 * - cancel: `draft -> cancelled`, atau `dispatched -> cancelled` dengan pembalik stok
 *   (`sales_reversal`), pembalik HPP, dan pengembalian `delivered_quantity` SO.
 *
 * `delivered` dan `cancelled` tidak dapat dibatalkan (422).
 */
class DeliverAndCancelDeliveryOrderAction
{
    public function __construct(
        private readonly StockPostingService $stockPosting,
        private readonly PostDeliveryOrderCogsJournalAction $cogsJournal,
        private readonly SalesOrderStatusSyncAction $salesOrderStatus,
    ) {}

    public function deliver(DeliveryOrder $deliveryOrder): DeliveryOrder
    {
        return TransactionRetrier::run(function () use ($deliveryOrder): DeliveryOrder {
            /** @var DeliveryOrder $locked */
            $locked = DeliveryOrder::query()->whereKey($deliveryOrder->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== DeliveryOrder::STATUS_DISPATCHED) {
                throw ValidationException::withMessages([
                    'status' => [__('delivery_orders.only_dispatched_deliverable')],
                ])->status(422);
            }

            $locked->forceFill(['status' => DeliveryOrder::STATUS_DELIVERED])->save();

            return $locked->refresh();
        }, 'concurrency.conflict');
    }

    public function cancel(DeliveryOrder $deliveryOrder): DeliveryOrder
    {
        return TransactionRetrier::run(function () use ($deliveryOrder): DeliveryOrder {
            /** @var DeliveryOrder $locked */
            $locked = DeliveryOrder::query()->whereKey($deliveryOrder->getKey())->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, [DeliveryOrder::STATUS_DELIVERED, DeliveryOrder::STATUS_CANCELLED], true)) {
                throw ValidationException::withMessages([
                    'status' => [__('delivery_orders.status_not_cancellable')],
                ])->status(422);
            }

            if ($locked->status === DeliveryOrder::STATUS_DRAFT) {
                $locked->forceFill(['status' => DeliveryOrder::STATUS_CANCELLED])->save();

                return $locked->refresh();
            }

            /** @var SalesOrder $order */
            $order = SalesOrder::query()->whereKey($locked->sales_order_id)->lockForUpdate()->firstOrFail();

            $locked->load('items');

            $soItems = SalesOrderItem::query()
                ->whereIn('id', $locked->items->pluck('sales_order_item_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $this->stockPosting->reverseDeliveryOrder($locked, StockPostingService::TRIGGER_CANCEL);
            $this->cogsJournal->reverse($locked);

            foreach ($locked->items as $item) {
                /** @var SalesOrderItem $soItem */
                $soItem = $soItems->get($item->sales_order_item_id);
                $restored = bcsub((string) $soItem->delivered_quantity, (string) $item->quantity_delivered, 2);
                $soItem->forceFill([
                    'delivered_quantity' => bccomp($restored, '0', 2) < 0 ? '0.00' : $restored,
                ])->save();
            }

            $this->salesOrderStatus->sync($order);

            $locked->forceFill(['status' => DeliveryOrder::STATUS_CANCELLED])->save();

            return $locked->refresh();
        }, 'concurrency.conflict');
    }
}
