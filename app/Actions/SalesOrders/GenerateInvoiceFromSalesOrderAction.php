<?php

namespace App\Actions\SalesOrders;

use App\Actions\SalesOrders\Concerns\CreatesSalesOrderDraftInvoice;
use App\Actions\SalesOrders\Concerns\ResolvesSalesOrderBilledStatus;
use App\Actions\Tax\SyncDocumentTaxLinesAction;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Pembuatan draft faktur dari SO (T1B-PR8, blueprint §3.4 #2 & §3.3 #4).
 *
 * Dua jalur, satu pintu masuk (`SalesOrderController::createInvoice`):
 *
 *   - Jasa / non-stok: dilimpahkan ke BillSalesOrderServiceItemsAction (perilaku v1.5 dipertahankan
 *     persis, termasuk 422 bila tagihan kedua tanpa sisa).
 *   - Stok: menagih qty TERKIRIM (surat jalan `dispatched`/`delivered`) yang belum ditagih. Sisa tagih
 *     per baris = `delivered_quantity - billed_quantity` pada SO item. Kunci baris SO mencegah penagihan
 *     ganda. Baris faktur menautkan `delivery_order_item_id`, dan pajak dihitung lewat SyncDocumentTaxLinesAction.
 */
class GenerateInvoiceFromSalesOrderAction
{
    use CreatesSalesOrderDraftInvoice;
    use ResolvesSalesOrderBilledStatus;

    private const QUANTITY_SCALE = 2;

    private const MONEY_SCALE = 2;

    private const RATIO_SCALE = 8;

    /** @var list<string> */
    private const STOCK_BILLABLE_DO_STATUSES = [
        DeliveryOrder::STATUS_DISPATCHED,
        DeliveryOrder::STATUS_DELIVERED,
    ];

    /** SO yang boleh menerbitkan faktur dari stok terkirim (tolak draft & cancelled). */
    private const BILLABLE_STATUSES = [
        SalesOrder::STATUS_CONFIRMED,
        SalesOrder::STATUS_PARTIALLY_DELIVERED,
        SalesOrder::STATUS_DELIVERED,
        SalesOrder::STATUS_PARTIALLY_BILLED,
    ];

    public function __construct(
        private readonly BillSalesOrderServiceItemsAction $billService,
        private readonly SyncDocumentTaxLinesAction $syncTaxLines,
    ) {}

    /**
     * @param  DeliveryOrder|null  $deliveryOrder  Surat jalan asal faktur (opsional). Bila diisi harus milik SO
     *                                             ini dan berstatus terkirim; bila null, memakai surat jalan terbaru.
     */
    public function execute(SalesOrder $salesOrder, ?int $createdBy, ?DeliveryOrder $deliveryOrder = null): CustomerInvoice
    {
        $hasStock = $this->hasBillableStock($salesOrder);

        if (! $hasStock) {
            // Jalur jasa: perilaku dan kontrak respons tetap sama dengan sebelumnya.
            return $this->billService->execute($salesOrder, $createdBy);
        }

        return $this->billDeliveredStock($salesOrder, $createdBy, $deliveryOrder);
    }

    /**
     * SO punya baris stok yang sudah terkirim tetapi belum ditagih.
     */
    private function hasBillableStock(SalesOrder $salesOrder): bool
    {
        return SalesOrderItem::query()
            ->where('sales_order_id', $salesOrder->id)
            ->where('item_type', SalesOrderItem::ITEM_TYPE_STOCKABLE)
            ->whereColumn('delivered_quantity', '>', 'billed_quantity')
            ->exists();
    }

    /**
     * SO mode standar dan ada sisa stok terkirim yang belum ditagih. Selain itu 422 (ValidationException).
     */
    private function billDeliveredStock(SalesOrder $salesOrder, ?int $createdBy, ?DeliveryOrder $deliveryOrder): CustomerInvoice
    {
        return TransactionRetrier::run(function () use ($salesOrder, $createdBy, $deliveryOrder): CustomerInvoice {
            /** @var SalesOrder $order */
            $order = SalesOrder::query()->whereKey($salesOrder->getKey())->lockForUpdate()->firstOrFail();

            if ($order->billing_mode !== SalesOrder::BILLING_MODE_STANDARD) {
                throw ValidationException::withMessages([
                    'billing_mode' => [__('sales_orders.not_standard_mode')],
                ]);
            }

            if (! in_array($order->status, self::BILLABLE_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'status' => [__('sales_orders.not_billable_status')],
                ]);
            }

            $sourceDeliveryOrderId = $this->resolveSourceDeliveryOrderId($order, $deliveryOrder);

            /** @var Collection<int, SalesOrderItem> $items */
            $items = SalesOrderItem::query()
                ->where('sales_order_id', $order->id)
                ->where('item_type', SalesOrderItem::ITEM_TYPE_STOCKABLE)
                ->whereColumn('delivered_quantity', '>', 'billed_quantity')
                ->lockForUpdate()
                ->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => [__('sales_orders.nothing_billable')],
                ]);
            }

            $invoice = $this->createSalesOrderDraftInvoice($order, Carbon::now(), [
                'subtotal' => '0.00',
                'tax_amount' => '0.00',
                'grand_total' => '0.00',
                'amount_due' => '0.00',
                'sales_order_id' => $order->id,
                'delivery_order_id' => $sourceDeliveryOrderId,
            ], $createdBy);

            $subtotal = '0';
            $tax = '0';

            foreach ($items as $item) {
                /** @var SalesOrderItem $item */
                $remaining = $this->billableQuantityFor($item, $sourceDeliveryOrderId);

                if (bccomp($remaining, '0', self::QUANTITY_SCALE) <= 0) {
                    continue;
                }

                [$lineSubtotal, $lineTax] = $this->deliveredLineAmounts($item, $remaining);

                $subtotal = bcadd($subtotal, $lineSubtotal, self::MONEY_SCALE);
                $tax = bcadd($tax, $lineTax, self::MONEY_SCALE);

                CustomerInvoiceItem::query()->create([
                    'customer_invoice_id' => $invoice->id,
                    'sales_order_item_id' => $item->id,
                    'delivery_order_item_id' => $this->deliveryOrderItemIdFor($order, $item, $sourceDeliveryOrderId),
                    'product_id' => $item->product_id,
                    'account_id' => $this->revenueAccountId($item),
                    'description' => $item->description,
                    'quantity' => $remaining,
                    'unit_id' => $item->unit_id,
                    'unit_price' => (string) $item->unit_price,
                    'discount_percent' => (string) $item->discount_percent,
                    'tax_percent' => (string) $item->tax_percent,
                    'line_total' => bcadd($lineSubtotal, $lineTax, self::MONEY_SCALE),
                ]);

                $item->forceFill([
                    'billed_quantity' => bcadd((string) $item->billed_quantity, $remaining, self::QUANTITY_SCALE),
                ])->save();
            }

            if (bccomp($subtotal, '0', self::MONEY_SCALE) === 0 && bccomp($tax, '0', self::MONEY_SCALE) === 0) {
                throw ValidationException::withMessages([
                    'items' => [__('sales_orders.nothing_billable')],
                ]);
            }

            $invoiceTotal = bcadd($subtotal, $tax, self::MONEY_SCALE);

            $invoice->forceFill([
                'subtotal' => $subtotal,
                'tax_amount' => $tax,
                'grand_total' => $invoiceTotal,
                'amount_due' => $invoiceTotal,
            ])->save();

            $taxGroupId = $order->items()->whereNotNull('tax_group_id')->value('tax_group_id');

            if ($taxGroupId !== null) {
                $this->syncTaxLines->execute($invoice, (int) $taxGroupId, $invoice->invoice_date->toDateString());
            }

            $newBilled = bcadd((string) $order->billed_amount, (string) $invoice->refresh()->grand_total, self::MONEY_SCALE);

            if (bccomp($newBilled, (string) $order->grand_total, self::MONEY_SCALE) > 0) {
                throw ValidationException::withMessages([
                    'items' => [__('sales_orders.milestone_exceeds_grand_total')],
                ]);
            }

            $order->forceFill([
                'billed_amount' => $newBilled,
                'status' => $this->nextBilledStatus($order, $newBilled),
            ])->save();

            return $invoice->refresh();
        }, 'concurrency.conflict');
    }

    /**
     * Surat jalan asal faktur. Surat jalan yang dipilih harus milik SO ini dan sudah terkirim;
     * selain itu 422 (tidak membocorkan keberadaan DO lain). Tanpa pilihan, memakai yang terbaru.
     */
    private function resolveSourceDeliveryOrderId(SalesOrder $order, ?DeliveryOrder $deliveryOrder): ?int
    {
        if ($deliveryOrder === null) {
            return $this->latestDispatchedDeliveryOrderId($order);
        }

        $valid = $deliveryOrder->sales_order_id === $order->id
            && in_array($deliveryOrder->status, self::STOCK_BILLABLE_DO_STATUSES, true);

        if (! $valid) {
            throw ValidationException::withMessages([
                'delivery_order_id' => [__('sales_orders.delivery_order_not_billable')],
            ]);
        }

        return (int) $deliveryOrder->id;
    }

    /**
     * Surat jalan terbaru yang sudah dikirim untuk SO ini (tautan header faktur; null bila tidak ada).
     */
    private function latestDispatchedDeliveryOrderId(SalesOrder $order): ?int
    {
        return DeliveryOrder::query()
            ->where('sales_order_id', $order->id)
            ->whereIn('status', self::STOCK_BILLABLE_DO_STATUSES)
            ->orderByDesc('id')
            ->value('id');
    }

    /**
     * Kuantitas yang ditagih untuk baris SO ini.
     *
     * - Tanpa DO eksplisit: sisa seluruh terkirim SO (delivered - billed).
     * - Dengan DO eksplisit: dibatasi ke qty terkirim pada DO tersebut dikurangi yang sudah ditagih untuk
     *   baris ini (cegah over-billing lintas DO). Penagihan terakhir memakai sisa-eksak (lihat billedLineAmounts).
     */
    private function billableQuantityFor(SalesOrderItem $item, ?int $sourceDeliveryOrderId): string
    {
        if ($sourceDeliveryOrderId === null) {
            return bcsub((string) $item->delivered_quantity, (string) $item->billed_quantity, self::QUANTITY_SCALE);
        }

        $deliveredOnSource = (string) DeliveryOrderItem::query()
            ->where('delivery_order_id', $sourceDeliveryOrderId)
            ->where('sales_order_item_id', $item->id)
            ->sum('quantity_delivered');

        $remainingOnSource = bcsub($deliveredOnSource, $this->billedFromDeliveryOrder($item, $sourceDeliveryOrderId), self::QUANTITY_SCALE);
        $outstanding = bcsub((string) $item->delivered_quantity, (string) $item->billed_quantity, self::QUANTITY_SCALE);

        return bccomp($remainingOnSource, $outstanding, self::QUANTITY_SCALE) < 0 ? $remainingOnSource : $outstanding;
    }

    /**
     * Kuantitas yang sudah ditagih untuk baris SO ini dari satu DO (lewat baris faktur yang menautkannya).
     */
    private function billedFromDeliveryOrder(SalesOrderItem $item, int $deliveryOrderId): string
    {
        $billed = CustomerInvoiceItem::query()
            ->join('customer_invoices', 'customer_invoices.id', '=', 'customer_invoice_items.customer_invoice_id')
            ->where('customer_invoices.delivery_order_id', $deliveryOrderId)
            ->where('customer_invoices.status', '!=', 'cancelled')
            ->where('customer_invoice_items.sales_order_item_id', $item->id)
            ->sum('customer_invoice_items.quantity');

        return number_format((float) $billed, self::QUANTITY_SCALE, '.', '');
    }

    /**
     * Baris DO yang memenuhi SO item ini (untuk tautan `delivery_order_item_id`). Bila DO sumber diberikan,
     * tautan HANYA ke baris DO tersebut (tidak salah ambil dari DO lain).
     */
    private function deliveryOrderItemIdFor(SalesOrder $order, SalesOrderItem $item, ?int $sourceDeliveryOrderId): ?int
    {
        return DeliveryOrderItem::query()
            ->where('sales_order_item_id', $item->id)
            ->when(
                $sourceDeliveryOrderId !== null,
                fn ($query) => $query->where('delivery_order_id', $sourceDeliveryOrderId),
                fn ($query) => $query->whereHas('deliveryOrder', fn ($dq) => $dq
                    ->where('sales_order_id', $order->id)
                    ->whereIn('status', self::STOCK_BILLABLE_DO_STATUSES)),
            )
            ->orderByDesc('id')
            ->value('id');
    }

    /**
     * Subtotal (DPP) dan pajak untuk kuantitas TERKIRIM yang belum ditagih, proporsional terhadap
     * nilai baris SO tersimpan (line_total & tax_amount untuk seluruh quantity pesanan).
     *
     * @return array{0: string, 1: string} [subtotal, tax]
     */
    private function deliveredLineAmounts(SalesOrderItem $item, string $remaining): array
    {
        // Penagihan terakhir (billed + remaining == quantity): sisa-eksak dari nilai tersimpan, tanpa
        // akumulasi pembulatan. Pola sama dengan BillSalesOrderServiceItemsAction::billedLineAmounts.
        $isLastBilling = bccomp(
            bcadd((string) $item->billed_quantity, $remaining, self::QUANTITY_SCALE),
            (string) $item->quantity,
            self::QUANTITY_SCALE,
        ) === 0;

        if ($isLastBilling) {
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
     * Akun pendapatan baris stok. Tanpa akun, penagihan ditolak agar jurnal AR tidak memakai akun tebakan.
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
