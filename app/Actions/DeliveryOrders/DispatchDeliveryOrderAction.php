<?php

namespace App\Actions\DeliveryOrders;

use App\Actions\AccountingPosting\PostDeliveryOrderCogsJournalAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\StockReservation;
use App\Services\Inventory\SalesBackorderDeliveryGuard;
use App\Services\Inventory\SalesLineStockQuantity;
use App\Services\StockPostingService;
use App\Services\StockReservationService;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Dispatch surat jalan `draft -> dispatched` (T1B-PR7, blueprint §3.3 #3).
 *
 * Satu transaksi dengan urutan kunci tetap: delivery_order -> sales_order -> sales_order_items, lalu produk dan reservasi
 * bila ada baris yang stoknya kurang (#2261).
 * Mencatat movement `sales`, HPP/COGS (kliring 1999-IBC bila lintas cabang), pemenuhan reservasi,
 * dan sinkronisasi status SO.
 */
class DispatchDeliveryOrderAction
{
    public function __construct(
        private readonly StockPostingService $stockPosting,
        private readonly StockReservationService $reservations,
        private readonly PostDeliveryOrderCogsJournalAction $cogsJournal,
        private readonly SalesOrderStatusSyncAction $salesOrderStatus,
        private readonly AssertPeriodOpenForPostingAction $periodOpen,
        private readonly SalesLineStockQuantity $stockQuantities,
        private readonly SalesBackorderDeliveryGuard $backorderGuard,
    ) {}

    public function execute(DeliveryOrder $deliveryOrder, ?int $dispatchedBy): DeliveryOrder
    {
        return TransactionRetrier::run(function () use ($deliveryOrder, $dispatchedBy): DeliveryOrder {
            /** @var DeliveryOrder $locked */
            $locked = DeliveryOrder::query()->whereKey($deliveryOrder->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== DeliveryOrder::STATUS_DRAFT) {
                throw ValidationException::withMessages([
                    'status' => [__('delivery_orders.only_draft_dispatchable')],
                ])->status(422);
            }

            /** @var SalesOrder $order */
            $order = SalesOrder::query()->whereKey($locked->sales_order_id)->lockForUpdate()->firstOrFail();

            // SO bisa sudah cancelled/completed sejak DO dibuat; tolak dispatch di luar status terbuka.
            if (! in_array($order->status, [SalesOrder::STATUS_CONFIRMED, SalesOrder::STATUS_PARTIALLY_DELIVERED], true)) {
                throw ValidationException::withMessages([
                    'sales_order_id' => [__('delivery_orders.sales_order_not_deliverable')],
                ])->status(422);
            }

            $this->periodOpen->execute((int) $locked->fiscal_year_id, $locked->delivery_date->toDateString());

            $locked->load('items');

            $soItems = SalesOrderItem::query()
                ->whereIn('id', $locked->items->pluck('sales_order_item_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // Duplikat sales_order_item_id dalam satu DO ditolak sebelum batas kuantitas dicek.
            $duplicates = $locked->items->pluck('sales_order_item_id')->duplicates();
            if ($duplicates->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'items' => [__('delivery_orders.over_delivery')],
                ])->status(422);
            }

            // Agregasi per SO item: total pengiriman harus <= quantity SO (menangkap multi-DO sekaligus).
            foreach ($locked->items as $item) {
                /** @var SalesOrderItem $soItem */
                $soItem = $soItems->get($item->sales_order_item_id);
                $delivered = (string) $soItem->delivered_quantity;
                $total = bcadd($delivered, (string) $item->quantity_delivered, 2);

                if (bccomp($total, (string) $soItem->quantity, 2) > 0) {
                    throw ValidationException::withMessages([
                        'items' => [__('delivery_orders.over_delivery')],
                    ])->status(422);
                }
            }

            $this->backorderGuard->assertDeliverable(
                $locked->items->mapWithKeys(fn (DeliveryOrderItem $item): array => [
                    $item->sales_order_item_id => $this->stockQuantities->toDispatch($item),
                ])->all(),
                (int) $locked->warehouse_id,
            );

            $locked->forceFill([
                'status' => DeliveryOrder::STATUS_DISPATCHED,
                'dispatched_by' => $dispatchedBy,
                'dispatched_at' => Carbon::now(),
            ])->save();

            $this->stockPosting->postDeliveryOrder($locked);

            $this->fulfillReservations($locked);

            $this->cogsJournal->execute($locked->refresh());

            foreach ($locked->items as $item) {
                /** @var SalesOrderItem $soItem */
                $soItem = $soItems->get($item->sales_order_item_id);
                $soItem->forceFill([
                    'delivered_quantity' => bcadd((string) $soItem->delivered_quantity, (string) $item->quantity_delivered, 2),
                ])->save();
            }

            $this->salesOrderStatus->sync($order);

            return $locked->refresh();
        }, 'concurrency.conflict');
    }

    private function fulfillReservations(DeliveryOrder $deliveryOrder): void
    {
        foreach ($deliveryOrder->items as $item) {
            $reservation = StockReservation::query()
                ->where('sales_order_item_id', $item->sales_order_item_id)
                ->where('warehouse_id', $deliveryOrder->warehouse_id)
                ->whereIn('status', StockReservation::HOLDING_STATUSES)
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($reservation === null) {
                continue;
            }

            $remaining = $reservation->remainingQty();
            $quantity = $this->stockQuantities->dispatched($item);
            $quantity = bccomp($quantity, $remaining, 2) > 0 ? $remaining : $quantity;

            if (bccomp($quantity, '0', 2) > 0) {
                $this->reservations->fulfill($reservation, $quantity);
            }
        }
    }
}
