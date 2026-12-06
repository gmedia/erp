<?php

namespace App\Actions\DeliveryOrders;

use App\Models\SalesOrder;
use App\Models\SalesOrderItem;

/**
 * Menyinkronkan status SO dari `delivered_quantity` baris stockable (T1B-PR7, blueprint §3.3 #3).
 *
 * - Semua baris stockable terpenuhi -> `delivered`.
 * - Sebagian terkirim -> `partially_delivered`.
 * - Tidak ada yang terkirim -> `confirmed` (bila sebelumnya dikirim sebagian/penuh).
 *
 * Status SO selain itu (draft, pending, billed, completed, cancelled) tidak disentuh.
 */
class SalesOrderStatusSyncAction
{
    private const DELIVERY_TRACKED_STATUSES = [
        SalesOrder::STATUS_CONFIRMED,
        SalesOrder::STATUS_PARTIALLY_DELIVERED,
        SalesOrder::STATUS_DELIVERED,
    ];

    public function sync(SalesOrder $order): void
    {
        if (! in_array($order->status, self::DELIVERY_TRACKED_STATUSES, true)) {
            return;
        }

        $stockable = SalesOrderItem::query()
            ->where('sales_order_id', $order->id)
            ->where('item_type', SalesOrderItem::ITEM_TYPE_STOCKABLE)
            ->get(['quantity', 'delivered_quantity']);

        if ($stockable->isEmpty()) {
            return;
        }

        $anyDelivered = $stockable->contains(fn (SalesOrderItem $item): bool => bccomp((string) $item->delivered_quantity, '0', 2) > 0);
        $allDelivered = $stockable->every(fn (SalesOrderItem $item): bool => bccomp((string) $item->delivered_quantity, (string) $item->quantity, 2) >= 0);

        $status = match (true) {
            $allDelivered => SalesOrder::STATUS_DELIVERED,
            $anyDelivered => SalesOrder::STATUS_PARTIALLY_DELIVERED,
            default => SalesOrder::STATUS_CONFIRMED,
        };

        if ($order->status !== $status) {
            $order->forceFill(['status' => $status])->save();
        }
    }
}
