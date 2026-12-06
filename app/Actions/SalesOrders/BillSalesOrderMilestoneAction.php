<?php

namespace App\Actions\SalesOrders;

use App\Actions\SalesOrders\Concerns\CreatesSalesOrderDraftInvoice;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderBillingMilestone;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Menagih satu termin milestone SO menjadi `CustomerInvoice` berstatus `draft`.
 *
 * Kunci & urutan: sales_orders (lockForUpdate) lalu milestone (lockForUpdate), sehingga dua penagihan
 * serentak untuk termin yang sama tidak bisa lolos. Batas: `billed_amount + amount <= grand_total`.
 *
 * Status SO setelah penagihan: `partially_billed`; `completed` bila seluruh total sudah tertagih
 * dan tidak ada sisa barang stok yang harus dikirim.
 *
 * @throws ValidationException 422 (status SO tidak valid, termin sudah ditagih, atau melewati total)
 */
class BillSalesOrderMilestoneAction
{
    use CreatesSalesOrderDraftInvoice;

    /** @var list<string> */
    private const BILLABLE_STATUSES = [
        SalesOrder::STATUS_CONFIRMED,
        SalesOrder::STATUS_PARTIALLY_DELIVERED,
        SalesOrder::STATUS_DELIVERED,
        SalesOrder::STATUS_PARTIALLY_BILLED,
    ];

    private const MONEY_SCALE = 2;

    public function execute(SalesOrder $salesOrder, SalesOrderBillingMilestone $milestone, ?int $createdBy): CustomerInvoice
    {
        return TransactionRetrier::run(function () use ($salesOrder, $milestone, $createdBy): CustomerInvoice {
            /** @var SalesOrder $order */
            $order = SalesOrder::query()->whereKey($salesOrder->getKey())->lockForUpdate()->firstOrFail();

            /** @var SalesOrderBillingMilestone $locked */
            $locked = SalesOrderBillingMilestone::query()
                ->whereKey($milestone->getKey())
                ->where('sales_order_id', $order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertBillable($order, $locked);

            $newBilled = bcadd((string) $order->billed_amount, (string) $locked->amount, self::MONEY_SCALE);

            if (bccomp($newBilled, (string) $order->grand_total, self::MONEY_SCALE) > 0) {
                throw ValidationException::withMessages([
                    'milestone' => [__('sales_orders.milestone_exceeds_grand_total')],
                ]);
            }

            $invoice = $this->createDraftInvoice($order, $locked, $createdBy);

            $locked->forceFill([
                'customer_invoice_id' => $invoice->id,
                'status' => SalesOrderBillingMilestone::STATUS_INVOICED,
            ])->save();

            $order->forceFill([
                'billed_amount' => $newBilled,
                'status' => $this->nextStatus($order, $newBilled),
            ])->save();

            return $invoice;
        }, 'concurrency.conflict');
    }

    /**
     * @throws ValidationException
     */
    private function assertBillable(SalesOrder $order, SalesOrderBillingMilestone $milestone): void
    {
        if (! in_array($order->status, self::BILLABLE_STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => [__('sales_orders.status_not_billable')],
            ]);
        }

        if ($order->billing_mode !== SalesOrder::BILLING_MODE_MILESTONE) {
            throw ValidationException::withMessages([
                'billing_mode' => [__('sales_orders.not_milestone_mode')],
            ]);
        }

        if ($milestone->status !== SalesOrderBillingMilestone::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'milestone' => [__('sales_orders.milestone_already_billed')],
            ]);
        }
    }

    /**
     * SO `completed` hanya bila semua total tertagih dan tidak ada barang stok yang belum dikirim.
     */
    private function nextStatus(SalesOrder $order, string $newBilled): string
    {
        $fullyBilled = bccomp($newBilled, (string) $order->grand_total, self::MONEY_SCALE) === 0;

        if (! $fullyBilled) {
            return SalesOrder::STATUS_PARTIALLY_BILLED;
        }

        return $this->hasUndeliveredStock($order)
            ? SalesOrder::STATUS_PARTIALLY_BILLED
            : SalesOrder::STATUS_COMPLETED;
    }

    private function hasUndeliveredStock(SalesOrder $order): bool
    {
        return $order->items()
            ->where('item_type', 'stockable')
            ->whereColumn('delivered_quantity', '<', 'quantity')
            ->exists();
    }

    private function createDraftInvoice(SalesOrder $order, SalesOrderBillingMilestone $milestone, ?int $createdBy): CustomerInvoice
    {
        $invoiceDate = Carbon::now();
        $invoice = $this->createSalesOrderDraftInvoice($order, $invoiceDate, [
            'subtotal' => $milestone->amount,
            'grand_total' => $milestone->amount,
            'amount_due' => $milestone->amount,
            'notes' => $milestone->name,
            'sales_order_id' => $order->id,
            'sales_order_milestone_id' => $milestone->id,
        ], $createdBy);

        CustomerInvoiceItem::query()->create([
            'customer_invoice_id' => $invoice->id,
            'description' => $milestone->name,
            'quantity' => '1.00',
            'unit_price' => $milestone->amount,
            'discount_percent' => '0.00',
            'tax_percent' => '0.00',
            'line_total' => $milestone->amount,
            'account_id' => $this->milestoneAccountId($order),
        ]);

        return $invoice;
    }

    /**
     * Akun pendapatan untuk termin diambil dari baris SO pertama yang punya akun (tidak ditebak).
     *
     * @throws ValidationException 422 bila tidak ada akun pendapatan pada pesanan
     */
    private function milestoneAccountId(SalesOrder $order): int
    {
        $accountId = $order->items()->whereNotNull('account_id')->value('account_id');

        if ($accountId === null) {
            throw ValidationException::withMessages([
                'items' => [__('sales_orders.revenue_account_required')],
            ]);
        }

        return (int) $accountId;
    }
}
