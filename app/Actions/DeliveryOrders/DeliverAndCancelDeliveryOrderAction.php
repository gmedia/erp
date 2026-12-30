<?php

namespace App\Actions\DeliveryOrders;

use App\Actions\AccountingPosting\PostDeliveryOrderCogsJournalAction;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\StockReservation;
use App\Services\Inventory\SalesLineStockQuantity;
use App\Services\StockPostingService;
use App\Services\StockReservationService;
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
        private readonly StockReservationService $reservations,
        private readonly SalesLineStockQuantity $stockQuantities,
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

    /**
     * Pembatalan status-gated: draft butuh `delivery_order.edit`, dispatched butuh `delivery_order.dispatch`.
     * Pengecekan dilakukan SETELAH lockForUpdate agar tidak ada race draft -> dispatched.
     */
    public function cancel(DeliveryOrder $deliveryOrder, bool $canEdit, bool $canDispatch): DeliveryOrder
    {
        return TransactionRetrier::run(function () use ($deliveryOrder, $canEdit, $canDispatch): DeliveryOrder {
            /** @var DeliveryOrder $locked */
            $locked = DeliveryOrder::query()->whereKey($deliveryOrder->getKey())->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, [DeliveryOrder::STATUS_DELIVERED, DeliveryOrder::STATUS_CANCELLED], true)) {
                throw ValidationException::withMessages([
                    'status' => [__('delivery_orders.status_not_cancellable')],
                ])->status(422);
            }

            if ($locked->status === DeliveryOrder::STATUS_DISPATCHED && ! $canDispatch) {
                abort(403);
            }

            if ($locked->status === DeliveryOrder::STATUS_DRAFT && ! $canEdit) {
                abort(403);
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

                $this->restoreReservation($locked, $item);
            }

            $this->salesOrderStatus->sync($order);

            $locked->forceFill(['status' => DeliveryOrder::STATUS_CANCELLED])->save();

            return $locked->refresh();
        }, 'concurrency.conflict');
    }

    /**
     * Membalik pemenuhan reservasi yang dibuat saat dispatch (gudang & SO item yang sama).
     * Kuantitas dibatasi `fulfilled_qty` agar tidak pernah negatif.
     */
    private function restoreReservation(DeliveryOrder $deliveryOrder, DeliveryOrderItem $item): void
    {
        $reservation = StockReservation::query()
            ->where('sales_order_item_id', $item->sales_order_item_id)
            ->where('warehouse_id', $deliveryOrder->warehouse_id)
            ->whereIn('status', [StockReservation::STATUS_ACTIVE, StockReservation::STATUS_PARTIALLY_FULFILLED, StockReservation::STATUS_FULFILLED])
            ->orderBy('id')
            ->lockForUpdate()
            ->first();

        if ($reservation === null) {
            return;
        }

        $fulfilled = (string) $reservation->fulfilled_qty;
        $dispatched = $this->stockQuantities->dispatched($item);
        $restore = bccomp($dispatched, $fulfilled, 2) > 0 ? $fulfilled : $dispatched;

        if (bccomp($restore, '0', 2) > 0) {
            $this->reservations->restoreFulfillment($reservation, $restore);
        }
    }
}
