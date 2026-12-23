<?php

namespace App\Actions\SalesOrders;

use App\Actions\DeliveryOrders\SalesOrderStatusSyncAction;
use App\Actions\SalesOrders\Concerns\CreatesSalesOrderDraftInvoice;
use App\Actions\SalesOrders\Concerns\ResolvesSalesOrderBilledStatus;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\SalesOrder;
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
 * Urutan kunci sama dengan penagihan: sales_orders, sales_order_items, lalu faktur.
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
            $before = $this->invoicedQuantities($invoice);

            $change();

            $this->applyDifference($order, $orderLines, $before, $this->invoicedQuantities($invoice));
        }, 'concurrency.conflict');
    }

    /**
     * Kuantitas yang ditagih faktur ini per baris SO. Faktur batal atau yang sudah dihapus tidak menagih apa pun.
     *
     * @return array<int, string>
     */
    private function invoicedQuantities(CustomerInvoice $invoice): array
    {
        $locked = CustomerInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->first();

        if ($locked === null || in_array($locked->status, self::INACTIVE_INVOICE_STATUSES, true)) {
            return [];
        }

        $quantities = [];

        /** @var CustomerInvoiceItem $line */
        foreach ($locked->items()->whereNotNull('sales_order_item_id')->lockForUpdate()->get() as $line) {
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
     * @throws ValidationException 422 bila melewati kuantitas terkirim (stok) atau kuantitas pesanan (jasa)
     */
    private function bill(SalesOrderItem $line, string $quantity, string $invoicedBefore): string
    {
        $billed = bcadd((string) $line->billed_quantity, $quantity, self::QUANTITY_SCALE);
        $limit = (string) ($line->isStockable() ? $line->delivered_quantity : $line->quantity);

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
            $billedAmount = $this->notNegative($billedAmount);
            $order->forceFill([
                'billed_amount' => $billedAmount,
                'status' => $this->nextBilledStatus($order, $billedAmount),
            ])->save();

            return;
        }

        // Tanpa kuantitas tertagih, nilainya pasti nol: sisa pembulatan PPN tidak boleh ikut memblokir tagihan
        // berikutnya. Status kembali mengikuti pengiriman.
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
