<?php

namespace App\Actions\SalesOrders;

use App\Actions\SalesOrders\Concerns\CreatesSalesOrderDraftInvoice;
use App\Actions\SalesOrders\Concerns\ResolvesSalesOrderBilledStatus;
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
 * - Hanya untuk `billing_mode = standard`; SO milestone ditagih lewat termin (422 bila tidak sesuai).
 * - Tidak butuh DeliveryOrder, gudang, atau reservasi stok.
 * - Hanya baris non-stok (`! isStockable()`) dengan sisa `quantity - billed_quantity > 0` yang ditagih.
 * - Nilai baris faktur mengikuti `line_total` & `tax_amount` tersimpan pada SO (inklusif diskon & pajak).
 *   Penagihan penuh sisa memakai nilai tersimpan persis; penagihan parsial memakai rasio sisa/kuantitas
 *   (bcmath). Penagihan terakhir memakai sisa exact agar tidak pernah berselisih 1 sen.
 *
 * @throws ValidationException 422 bila status/mode tidak boleh ditagih atau tidak ada sisa jasa yang bisa ditagih
 */
class BillSalesOrderServiceItemsAction
{
    use CreatesSalesOrderDraftInvoice;
    use ResolvesSalesOrderBilledStatus;

    /** @var list<string> */
    private const BILLABLE_STATUSES = [
        SalesOrder::STATUS_CONFIRMED,
        SalesOrder::STATUS_PARTIALLY_DELIVERED,
        SalesOrder::STATUS_DELIVERED,
        SalesOrder::STATUS_PARTIALLY_BILLED,
    ];

    private const QUANTITY_SCALE = 2;

    private const MONEY_SCALE = 2;

    private const RATIO_SCALE = 8;

    public function execute(SalesOrder $salesOrder, ?int $createdBy): CustomerInvoice
    {
        return TransactionRetrier::run(function () use ($salesOrder, $createdBy): CustomerInvoice {
            /** @var SalesOrder $order */
            $order = SalesOrder::query()->whereKey($salesOrder->getKey())->lockForUpdate()->firstOrFail();

            $this->assertBillable($order);

            /** @var Collection<int, SalesOrderItem> $lines */
            $lines = $order->items()
                ->with('product')
                ->lockForUpdate()
                ->get()
                ->reject(fn (SalesOrderItem $item): bool => $item->isStockable())
                ->filter(fn (SalesOrderItem $item): bool => bccomp($this->remainingQuantity($item), '0', self::QUANTITY_SCALE) > 0)
                ->values();

            if ($lines->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => [__('sales_orders.nothing_billable')],
                ]);
            }

            $invoiceDate = Carbon::now();

            $invoice = $this->createSalesOrderDraftInvoice($order, $invoiceDate, [
                'subtotal' => '0.00',
                'tax_amount' => '0.00',
                'grand_total' => '0.00',
                'amount_due' => '0.00',
                'sales_order_id' => $order->id,
            ], $createdBy);

            $subtotal = '0';
            $tax = '0';

            foreach ($lines as $item) {
                $remaining = $this->remainingQuantity($item);
                [$lineSubtotal, $lineTax] = $this->billedLineAmounts($item, $remaining);
                $lineTotal = bcadd($lineSubtotal, $lineTax, self::MONEY_SCALE);

                $subtotal = bcadd($subtotal, $lineSubtotal, self::MONEY_SCALE);
                $tax = bcadd($tax, $lineTax, self::MONEY_SCALE);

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
                    'line_total' => $lineTotal,
                ]);

                $item->forceFill([
                    'billed_quantity' => bcadd((string) $item->billed_quantity, $remaining, self::QUANTITY_SCALE),
                ])->save();
            }

            $invoiceTotal = bcadd($subtotal, $tax, self::MONEY_SCALE);
            $newBilled = bcadd((string) $order->billed_amount, $invoiceTotal, self::MONEY_SCALE);

            if (bccomp($newBilled, (string) $order->grand_total, self::MONEY_SCALE) > 0) {
                throw ValidationException::withMessages([
                    'items' => [__('sales_orders.milestone_exceeds_grand_total')],
                ]);
            }

            $invoice->forceFill([
                'subtotal' => $subtotal,
                'tax_amount' => $tax,
                'grand_total' => $invoiceTotal,
                'amount_due' => $invoiceTotal,
            ])->save();

            $order->forceFill([
                'billed_amount' => $newBilled,
                'status' => $this->nextBilledStatus($order, $newBilled),
            ])->save();

            return $invoice;
        }, 'concurrency.conflict');
    }

    /**
     * @throws ValidationException 422 bila mode milestone atau status tidak boleh ditagih langsung
     */
    private function assertBillable(SalesOrder $order): void
    {
        if ($order->billing_mode !== SalesOrder::BILLING_MODE_STANDARD) {
            throw ValidationException::withMessages([
                'billing_mode' => [__('sales_orders.not_standard_mode')],
            ]);
        }

        if (! in_array($order->status, self::BILLABLE_STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => [__('sales_orders.status_not_billable')],
            ]);
        }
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
     * Subtotal (DPP) dan pajak untuk sisa kuantitas baris, proporsional terhadap nilai tersimpan.
     *
     * @return array{0: string, 1: string} [subtotal, tax]
     */
    private function billedLineAmounts(SalesOrderItem $item, string $remaining): array
    {
        $fullLine = bccomp((string) $item->quantity, $remaining, self::QUANTITY_SCALE) === 0
            && bccomp((string) $item->billed_quantity, '0', self::QUANTITY_SCALE) === 0;

        if ($fullLine) {
            $lineTotal = (string) $item->line_total;
            $tax = (string) $item->tax_amount;

            return [bcsub($lineTotal, $tax, self::MONEY_SCALE), $tax];
        }

        $isLastBilling = bccomp(
            bcadd((string) $item->billed_quantity, $remaining, self::QUANTITY_SCALE),
            (string) $item->quantity,
            self::QUANTITY_SCALE,
        ) === 0;

        if ($isLastBilling) {
            // Sisa exact: total baris tersimpan dikurangi bagian yang sudah pernah ditagih (tidak ada
            // akumulasi pembulatan). Pajak juga sisa exact.
            $billedLineTotal = $this->proportion((string) $item->line_total, (string) $item->billed_quantity, (string) $item->quantity);
            $billedTax = $this->proportion((string) $item->tax_amount, (string) $item->billed_quantity, (string) $item->quantity);
            $lineTotal = bcsub((string) $item->line_total, $billedLineTotal, self::MONEY_SCALE);
            $tax = bcsub((string) $item->tax_amount, $billedTax, self::MONEY_SCALE);

            return [bcsub($lineTotal, $tax, self::MONEY_SCALE), $tax];
        }

        $lineTotal = $this->proportion((string) $item->line_total, $remaining, (string) $item->quantity);
        $tax = $this->proportion((string) $item->tax_amount, $remaining, (string) $item->quantity);

        return [bcsub($lineTotal, $tax, self::MONEY_SCALE), $tax];
    }

    /**
     * nilai * bagian / total, dibulatkan ke 2 desimal (bcmath).
     */
    private function proportion(string $value, string $part, string $whole): string
    {
        if (bccomp($whole, '0', self::QUANTITY_SCALE) <= 0) {
            return '0.00';
        }

        return bcdiv(bcmul($value, $part, self::RATIO_SCALE), $whole, self::MONEY_SCALE);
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
