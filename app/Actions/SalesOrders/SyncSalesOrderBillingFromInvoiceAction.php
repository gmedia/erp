<?php

namespace App\Actions\SalesOrders;

use App\Actions\DeliveryOrders\SalesOrderStatusSyncAction;
use App\Actions\SalesOrders\Concerns\CreatesSalesOrderDraftInvoice;
use App\Actions\SalesOrders\Concerns\ResolvesSalesOrderBilledStatus;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderBillingMilestone;
use App\Models\SalesOrderItem;
use App\Support\Database\TransactionRetrier;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Validation\ValidationException;

/**
 * Menjaga `billed_quantity`, `billed_amount`, dan status SO tetap sesuai saat faktur yang menagihnya disunting,
 * dibatalkan, atau dihapus (#2010).
 *
 * Yang diterapkan adalah selisih kuantitas faktur ini sebelum dan sesudah perubahan, bukan hitung ulang dari seluruh
 * baris faktur. Draf yang disunting sebelum #2006 kehilangan tautannya, jadi hitung ulang akan menganggap kuantitasnya
 * belum ditagih dan membuka tagihan ganda.
 *
 * Pembatalan faktur yang sudah dijurnal juga lewat sini (#2058). Seluruh kuantitasnya dilepas; barang yang sudah
 * diretur tetap tidak bisa ditagih lagi karena batas tagihnya dikurangi retur (ResolvesSalesOrderBillableQuantity).
 *
 * Faktur termin tidak punya baris bertautan: terminnya dilepas utuh saat faktur draf dihapus atau dibatalkan (#2032).
 * Termin di faktur yang sudah dikirim tidak dilepas.
 *
 * Urutan kunci sama dengan penagihan: sales_orders, sales_order_items atau termin, lalu faktur.
 */
class SyncSalesOrderBillingFromInvoiceAction
{
    use CreatesSalesOrderDraftInvoice;
    use ResolvesSalesOrderBilledStatus;

    /** @var list<string> */
    private const INACTIVE_INVOICE_STATUSES = ['cancelled', 'void'];

    public function __construct(
        private readonly SalesOrderStatusSyncAction $deliveryStatus,
    ) {}

    /**
     * @param  Closure(): void  $change  Perubahan faktur; dijalankan di dalam transaksi setelah SO terkunci.
     *
     * @throws ValidationException 422 bila kuantitas dinaikkan melewati yang masih bisa ditagih
     */
    public function execute(CustomerInvoice $invoice, Closure $change): void
    {
        TransactionRetrier::run(function () use ($invoice, $change): void {
            $order = $invoice->sales_order_id === null
                ? null
                : SalesOrder::query()->whereKey($invoice->sales_order_id)->lockForUpdate()->first();

            if ($order === null) {
                $change();

                return;
            }

            $orderLines = $order->items()->with('product')->lockForUpdate()->get();
            $milestone = $this->lockInvoicedMilestone($order, $invoice);
            $current = $this->lockInvoice($invoice);
            $before = $this->invoicedQuantities($current);
            $wasDraft = $current?->status === 'draft';

            $change();

            $current = $this->lockInvoice($invoice);
            $this->applyDifference($order, $orderLines, $before, $this->invoicedQuantities($current));

            if ($milestone !== null && $wasDraft && ! $this->isActive($current)) {
                $this->releaseMilestone($order, $milestone);
            }
        }, 'concurrency.conflict');
    }

    private function lockInvoicedMilestone(SalesOrder $order, CustomerInvoice $invoice): ?SalesOrderBillingMilestone
    {
        return SalesOrderBillingMilestone::query()
            ->where('sales_order_id', $order->getKey())
            ->where('customer_invoice_id', $invoice->getKey())
            ->where('status', SalesOrderBillingMilestone::STATUS_INVOICED)
            ->lockForUpdate()
            ->first();
    }

    private function lockInvoice(CustomerInvoice $invoice): ?CustomerInvoice
    {
        return CustomerInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->first();
    }

    /**
     * @phpstan-assert-if-true CustomerInvoice $invoice
     */
    private function isActive(?CustomerInvoice $invoice): bool
    {
        return $invoice !== null && ! in_array($invoice->status, self::INACTIVE_INVOICE_STATUSES, true);
    }

    /**
     * Kuantitas yang ditagih faktur ini per baris SO. Faktur batal atau yang sudah dihapus tidak menagih apa pun.
     *
     * @return array<int, string>
     */
    private function invoicedQuantities(?CustomerInvoice $invoice): array
    {
        if (! $this->isActive($invoice)) {
            return [];
        }

        $quantities = [];

        /** @var CustomerInvoiceItem $line */
        foreach ($invoice->items()->whereNotNull('sales_order_item_id')->lockForUpdate()->get() as $line) {
            $orderLineId = (int) $line->sales_order_item_id;
            $quantities[$orderLineId] = bcadd($quantities[$orderLineId] ?? '0', (string) $line->quantity, self::QUANTITY_SCALE);
        }

        return $quantities;
    }

    /**
     * @param  EloquentCollection<int, SalesOrderItem>  $orderLines
     * @param  array<int, string>  $before
     * @param  array<int, string>  $after
     */
    private function applyDifference(SalesOrder $order, EloquentCollection $orderLines, array $before, array $after): void
    {
        $billedAmount = (string) $order->billed_amount;
        $changed = false;

        foreach ($orderLines as $line) {
            $invoicedBefore = $before[$line->id] ?? '0';
            $difference = bcsub($after[$line->id] ?? '0', $invoicedBefore, self::QUANTITY_SCALE);
            $direction = bccomp($difference, '0', self::QUANTITY_SCALE);

            if ($direction === 0) {
                continue;
            }

            $changed = true;
            $billedAmount = $direction > 0
                ? bcadd($billedAmount, $this->bill($line, $difference, $invoicedBefore), self::MONEY_SCALE)
                : bcsub($billedAmount, $this->release($line, bcsub('0', $difference, self::QUANTITY_SCALE)), self::MONEY_SCALE);
        }

        if ($changed) {
            $this->updateOrder($order, $orderLines, $billedAmount);
        }
    }

    /**
     * Menambah kuantitas tertagih dan mengembalikan nilainya menurut harga pesanan.
     *
     * @throws ValidationException 422 bila melewati kuantitas terkirim dikurangi retur (stok) atau kuantitas pesanan (jasa)
     */
    private function bill(SalesOrderItem $line, string $quantity, string $invoicedBefore): string
    {
        $billed = bcadd((string) $line->billed_quantity, $quantity, self::QUANTITY_SCALE);
        $limit = $this->billableLimit($line, $this->uncreditedReturns(new EloquentCollection([$line])));

        if (bccomp($billed, $limit, self::QUANTITY_SCALE) > 0) {
            $billedElsewhere = bcsub((string) $line->billed_quantity, $invoicedBefore, self::QUANTITY_SCALE);

            throw ValidationException::withMessages([
                'items' => [__('customer_invoices.line_quantity_exceeds_billable', [
                    'item' => $line->description,
                    'max' => $this->notNegative(bcsub($limit, $billedElsewhere, self::QUANTITY_SCALE)),
                ])],
            ]);
        }

        $amount = $this->orderAmount($line, $quantity);
        $line->forceFill(['billed_quantity' => $billed])->save();

        return $amount;
    }

    /**
     * Mengurangi kuantitas tertagih (minimum nol) dan mengembalikan nilai yang dilepas: sama persis dengan yang akan
     * ditambahkan bila kuantitas itu ditagih lagi.
     */
    private function release(SalesOrderItem $line, string $quantity): string
    {
        $billed = (string) $line->billed_quantity;
        $remaining = $this->notNegative(bcsub($billed, $quantity, self::QUANTITY_SCALE));

        $line->forceFill(['billed_quantity' => $remaining])->save();

        return $this->orderAmount($line, bcsub($billed, $remaining, self::QUANTITY_SCALE));
    }

    /**
     * Mengembalikan termin ke `pending` dan mengurangi `billed_amount` sebesar nilai termin, yaitu nilai yang
     * ditambahkan BillSalesOrderMilestoneAction (bukan nilai faktur, yang bisa berubah selagi draf).
     */
    private function releaseMilestone(SalesOrder $order, SalesOrderBillingMilestone $milestone): void
    {
        $milestone->forceFill([
            'customer_invoice_id' => null,
            'status' => SalesOrderBillingMilestone::STATUS_PENDING,
        ])->save();

        $billedAmount = bcsub((string) $order->billed_amount, (string) $milestone->amount, self::MONEY_SCALE);

        if (bccomp($billedAmount, '0', self::MONEY_SCALE) > 0) {
            $this->markBilled($order, $billedAmount);

            return;
        }

        $this->markUnbilled($order);
    }

    /**
     * Nilai menurut harga pesanan, bukan harga faktur: mengubah harga di draf tidak mengubah berapa bagian pesanan
     * yang sudah ditagih.
     */
    private function orderAmount(SalesOrderItem $line, string $quantity): string
    {
        [$subtotal, $tax] = $this->billedLineAmounts($line, $quantity);

        return bcadd($subtotal, $tax, self::MONEY_SCALE);
    }

    /**
     * @param  EloquentCollection<int, SalesOrderItem>  $orderLines
     */
    private function updateOrder(SalesOrder $order, EloquentCollection $orderLines, string $billedAmount): void
    {
        $stillBilled = $orderLines->contains(
            fn (SalesOrderItem $line): bool => bccomp((string) $line->billed_quantity, '0', self::QUANTITY_SCALE) > 0,
        );

        if ($stillBilled) {
            $this->markBilled($order, $this->notNegative($billedAmount));

            return;
        }

        // Tanpa kuantitas tertagih, nilainya pasti nol: sisa pembulatan PPN tidak boleh ikut memblokir tagihan
        // berikutnya.
        $this->markUnbilled($order);
    }

    private function markBilled(SalesOrder $order, string $billedAmount): void
    {
        $order->forceFill([
            'billed_amount' => $billedAmount,
            'status' => $this->nextBilledStatus($order, $billedAmount),
        ])->save();
    }

    /**
     * Pesanan yang tidak lagi punya tagihan: status kembali mengikuti pengiriman.
     */
    private function markUnbilled(SalesOrder $order): void
    {
        $order->forceFill([
            'billed_amount' => '0.00',
            'status' => SalesOrder::STATUS_CONFIRMED,
        ]);
        $this->deliveryStatus->sync($order);
        $order->save();
    }

    private function notNegative(string $value): string
    {
        return bccomp($value, '0', self::QUANTITY_SCALE) > 0 ? $value : '0.00';
    }
}
