<?php

namespace App\Actions\SalesOrders\Concerns;

use App\Models\SalesOrder;
use App\Models\SalesOrderItem;

/**
 * Status SO berikutnya setelah penagihan, dipakai bersama penagihan jasa dan milestone.
 *
 * SO berpindah ke `completed` hanya bila total sudah tertagih penuh DAN tidak ada baris stok
 * yang masih menunggu pengiriman. Selain itu tetap `partially_billed`.
 *
 * Pada mode standar, barang yang diretur sebelum ditagih tidak akan pernah ditagih. Pesanan seperti itu dianggap
 * tertagih penuh begitu semua barisnya mencapai batas tagih, walau nilainya di bawah total pesanan (#2058).
 */
trait ResolvesSalesOrderBilledStatus
{
    use ResolvesSalesOrderBillableQuantity;

    private const BILLED_SCALE = 2;

    protected function nextBilledStatus(SalesOrder $order, string $newBilled): string
    {
        $fullyBilled = bccomp($newBilled, (string) $order->grand_total, self::BILLED_SCALE) >= 0
            || $this->onlyReturnedGoodsUnbilled($order);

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

    /**
     * Ada barang yang diretur, dan selain barang itu tidak ada lagi yang bisa ditagih.
     */
    private function onlyReturnedGoodsUnbilled(SalesOrder $order): bool
    {
        if ($order->billing_mode !== SalesOrder::BILLING_MODE_STANDARD) {
            return false;
        }

        $lines = $order->items()->with('product')->get();
        $returns = $this->uncreditedReturns($lines);

        return $returns !== [] && $lines->every(fn (SalesOrderItem $line): bool => bccomp(
            (string) $line->billed_quantity,
            $this->billableLimit($line, $returns),
            self::BILLED_SCALE,
        ) >= 0);
    }
}
