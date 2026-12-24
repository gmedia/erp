<?php

namespace App\Actions\SalesOrders\Concerns;

use App\Models\DeliveryOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * Batas kuantitas baris SO yang boleh ditagih, dipakai bersama semua jalur penagihan (#2058):
 *
 *   terkirim - retur terkonfirmasi yang nota kreditnya belum diterapkan
 *
 * Retur yang nota kreditnya sudah `applied` tidak dikurangkan lagi: barangnya ada di `billed_quantity` dan nilainya sudah
 * dipotong dari faktur. Nota kredit yang baru `confirmed` belum memotong apa pun dan fakturnya masih bisa dibatalkan.
 *
 * `delivered_quantity` tidak diturunkan oleh retur, karena pengiriman dan MRP membacanya sebagai jumlah yang sudah dikirim.
 */
trait ResolvesSalesOrderBillableQuantity
{
    private const BILLABLE_SCALE = 2;

    /**
     * Kuantitas retur yang mengurangi batas tagih, per id baris SO. Baris tanpa retur tidak ikut.
     *
     * Dibaca dengan kunci bersama supaya retur yang baru dikonfirmasi tetap terhitung walau transaksi ini sudah punya
     * snapshot yang lebih lama. Pemanggil di dalam transaksi harus sudah mengunci SO.
     *
     * @param  Collection<int, SalesOrderItem>  $lines
     * @param  int|null  $deliveryOrderId  Batasi ke retur dari surat jalan ini
     * @return array<int, string>
     */
    protected function uncreditedReturns(Collection $lines, ?int $deliveryOrderId = null): array
    {
        if ($lines->isEmpty()) {
            return [];
        }

        return SalesReturnItem::query()
            ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
            ->join('delivery_orders', 'delivery_orders.id', '=', 'sales_returns.delivery_order_id')
            ->leftJoin('credit_notes', 'credit_notes.id', '=', 'sales_returns.credit_note_id')
            ->whereIn('sales_return_items.sales_order_item_id', $lines->pluck('id'))
            ->where('sales_returns.status', SalesReturn::STATUS_CONFIRMED)
            // Membatalkan surat jalan sudah menurunkan `delivered_quantity` sebesar seluruh isinya, termasuk yang diretur.
            ->where('delivery_orders.status', '!=', DeliveryOrder::STATUS_CANCELLED)
            ->where(fn (Builder $query) => $query
                ->whereNull('credit_notes.id')
                ->orWhere('credit_notes.status', '!=', 'applied'))
            ->when($deliveryOrderId !== null, fn (Builder $query) => $query->where('sales_returns.delivery_order_id', $deliveryOrderId))
            ->groupBy('sales_return_items.sales_order_item_id')
            ->selectRaw('sales_return_items.sales_order_item_id AS line_id, SUM(sales_return_items.quantity) AS returned')
            ->sharedLock()
            ->toBase()
            ->pluck('returned', 'line_id')
            ->map(fn (mixed $quantity): string => bcadd((string) $quantity, '0', self::BILLABLE_SCALE))
            ->all();
    }

    /**
     * Kuantitas terkirim yang masih di tangan pelanggan. Tidak pernah negatif.
     *
     * @param  array<int, string>  $returns  Hasil uncreditedReturns()
     */
    protected function netDeliveredQuantity(SalesOrderItem $line, array $returns): string
    {
        $net = bcsub((string) $line->delivered_quantity, $returns[$line->id] ?? '0', self::BILLABLE_SCALE);

        return bccomp($net, '0', self::BILLABLE_SCALE) > 0 ? $net : '0.00';
    }

    /**
     * Batas tagih baris: barang stok menurut yang terkirim dikurangi retur, jasa menurut kuantitas pesanan.
     *
     * @param  array<int, string>  $returns  Hasil uncreditedReturns()
     */
    protected function billableLimit(SalesOrderItem $line, array $returns): string
    {
        return $line->isStockable() ? $this->netDeliveredQuantity($line, $returns) : (string) $line->quantity;
    }
}
