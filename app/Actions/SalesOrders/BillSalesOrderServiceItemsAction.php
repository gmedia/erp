<?php

namespace App\Actions\SalesOrders;

use App\Actions\SalesOrders\Concerns\CreatesSalesOrderDraftInvoice;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Penagihan langsung untuk baris jasa/non-stok pada SO mode standar (blueprint §3.4 #2).
 *
 * - Tidak butuh DeliveryOrder, gudang, atau reservasi stok.
 * - Hanya baris `service` / `non_stock` dengan sisa `quantity - billed_quantity > 0` yang ditagih.
 * - Satu faktur draft memuat seluruh sisa tersebut; setiap baris invoice mengacu `sales_order_item_id`.
 * - `billed_quantity` dinaikkan per baris, `billed_amount` SO bertambah (bcmath), dan `billed_amount` tidak
 *   pernah melewati `grand_total`.
 *
 * @throws ValidationException 422 bila status tidak boleh ditagih atau tidak ada sisa jasa yang bisa ditagih
 */
class BillSalesOrderServiceItemsAction
{
    use CreatesSalesOrderDraftInvoice;

    /** @var list<string> */
    private const BILLABLE_STATUSES = [
        SalesOrder::STATUS_CONFIRMED,
        SalesOrder::STATUS_PARTIALLY_DELIVERED,
        SalesOrder::STATUS_DELIVERED,
        SalesOrder::STATUS_PARTIALLY_BILLED,
    ];

    private const QUANTITY_SCALE = 2;

    private const MONEY_SCALE = 2;

    public function execute(SalesOrder $salesOrder, ?int $createdBy): CustomerInvoice
    {
        return TransactionRetrier::run(function () use ($salesOrder, $createdBy): CustomerInvoice {
            /** @var SalesOrder $order */
            $order = SalesOrder::query()->whereKey($salesOrder->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($order->status, self::BILLABLE_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'status' => [__('sales_orders.status_not_billable')],
                ]);
            }

            /** @var Collection<int, SalesOrderItem> $lines */
            $lines = $order->items()
                ->whereIn('item_type', [SalesOrderItem::ITEM_TYPE_SERVICE, SalesOrderItem::ITEM_TYPE_NON_STOCK])
                ->lockForUpdate()
                ->get()
                ->filter(fn (SalesOrderItem $item): bool => $this->remainingQuantity($item) > 0)
                ->values();

            if ($lines->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => [__('sales_orders.nothing_billable')],
                ]);
            }

            $invoiceDate = Carbon::now();
            $invoiceTotal = '0';

            $invoice = $this->createSalesOrderDraftInvoice($order, $invoiceDate, [
                'subtotal' => '0.00',
                'grand_total' => '0.00',
                'amount_due' => '0.00',
                'sales_order_id' => $order->id,
            ], $createdBy);

            foreach ($lines as $item) {
                $remaining = $this->remainingQuantity($item);
                $lineAmount = bcmul($remaining, (string) $item->unit_price, self::MONEY_SCALE);
                $invoiceTotal = bcadd($invoiceTotal, $lineAmount, self::MONEY_SCALE);

                CustomerInvoiceItem::query()->create([
                    'customer_invoice_id' => $invoice->id,
                    'sales_order_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'account_id' => $this->revenueAccountId($item),
                    'description' => $item->description,
                    'quantity' => $remaining,
                    'unit_id' => $item->unit_id,
                    'unit_price' => (string) $item->unit_price,
                    'discount_percent' => (string) $item->discount_percent,
                    'tax_percent' => (string) $item->tax_percent,
                    'line_total' => $lineAmount,
                ]);

                $item->forceFill([
                    'billed_quantity' => bcadd((string) $item->billed_quantity, $remaining, self::QUANTITY_SCALE),
                ])->save();
            }

            $newBilled = bcadd((string) $order->billed_amount, $invoiceTotal, self::MONEY_SCALE);

            if (bccomp($newBilled, (string) $order->grand_total, self::MONEY_SCALE) > 0) {
                throw ValidationException::withMessages([
                    'items' => [__('sales_orders.milestone_exceeds_grand_total')],
                ]);
            }

            $invoice->forceFill([
                'subtotal' => $invoiceTotal,
                'grand_total' => $invoiceTotal,
                'amount_due' => $invoiceTotal,
            ])->save();

            $order->forceFill([
                'billed_amount' => $newBilled,
                'status' => SalesOrder::STATUS_PARTIALLY_BILLED,
            ])->save();

            return $invoice;
        }, 'concurrency.conflict');
    }

    /**
     * Sisa kuantitas yang belum ditagih (bcmath, skala 2). Tidak pernah negatif.
     */
    private function remainingQuantity(SalesOrderItem $item): string
    {
        $remaining = bcsub((string) $item->quantity, (string) $item->billed_quantity, self::QUANTITY_SCALE);

        return bccomp($remaining, '0', self::QUANTITY_SCALE) > 0 ? $remaining : '0';
    }

    /**
     * Akun pendapatan baris jasa. Tanpa akun, penagihan ditolak agar jurnal AR tidak memakai akun tebakan.
     *
     * @throws ValidationException 422
     */
    private function revenueAccountId(SalesOrderItem $item): int
    {
        if ($item->account_id === null) {
            throw ValidationException::withMessages([
                'items' => [__('sales_orders.revenue_account_required')],
            ]);
        }

        return (int) $item->account_id;
    }
}
