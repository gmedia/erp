<?php

namespace App\Actions\SalesOrders\Concerns;

use App\Models\SalesOrder;

/**
 * Status SO berikutnya setelah penagihan, dipakai bersama penagihan jasa dan milestone.
 *
 * SO berpindah ke `completed` hanya bila total sudah tertagih penuh DAN tidak ada baris stok
 * yang masih menunggu pengiriman. Selain itu tetap `partially_billed`.
 */
trait ResolvesSalesOrderBilledStatus
{
    private const BILLED_SCALE = 2;

    protected function nextBilledStatus(SalesOrder $order, string $newBilled): string
    {
        $fullyBilled = bccomp($newBilled, (string) $order->grand_total, self::BILLED_SCALE) >= 0;

        if (! $fullyBilled) {
            return SalesOrder::STATUS_PARTIALLY_BILLED;
        }

        return $this->hasUndeliveredStock($order)
            ? SalesOrder::STATUS_PARTIALLY_BILLED
            : SalesOrder::STATUS_COMPLETED;
    }

    /**
     * Baris stok sungguhan yang belum terkirim penuh. Memakai `isStockable()` agar konsisten
     * dengan `StockReservationService` (jasa yang ber-`item_type = stockable` tidak dihitung).
     */
    protected function hasUndeliveredStock(SalesOrder $order): bool
    {
        return $order->items()
            ->with('product')
            ->get()
            ->contains(fn ($item): bool => $item->isStockable()
                && bccomp((string) $item->delivered_quantity, (string) $item->quantity, 2) < 0);
    }
}
