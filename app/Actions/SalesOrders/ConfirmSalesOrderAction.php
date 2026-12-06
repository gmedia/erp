<?php

namespace App\Actions\SalesOrders;

use App\Models\Customer;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\TaxDocumentLine;
use App\Models\TaxRule;
use App\Services\StockReservationService;
use App\Services\Tax\TaxCalculatorService;
use App\Services\Tax\TaxRuleLookupService;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Konfirmasi SO (blueprint §3.3 #1–2) dan pembatalannya.
 *
 * Seluruh langkah berjalan dalam satu transaksi dengan urutan kunci yang tetap:
 *   1. `sales_orders` (lockForUpdate)  2. `customers` (lockForUpdate, serialisasi batas kredit)
 *   3. produk & reservasi (dikunci oleh StockReservationService, urut product_id, warehouse_id).
 * Dua konfirmasi serentak untuk pelanggan yang sama tidak bisa lolos batas kredit bersamaan.
 */
class ConfirmSalesOrderAction
{
    private const CONFIRMABLE_STATUSES = [
        SalesOrder::STATUS_DRAFT,
        SalesOrder::STATUS_PENDING_APPROVAL,
    ];

    private const CANCEL_BLOCKED_STATUSES = [
        SalesOrder::STATUS_DELIVERED,
        SalesOrder::STATUS_COMPLETED,
        SalesOrder::STATUS_CANCELLED,
    ];

    public function __construct(
        private readonly CheckCustomerCreditLimitAction $creditLimit,
        private readonly StockReservationService $reservations,
        private readonly TaxRuleLookupService $taxRules,
        private readonly TaxCalculatorService $taxCalculator,
    ) {}

    /**
     * @throws ValidationException 422 bila status tidak boleh dikonfirmasi, baris kosong, atau batas kredit terlampaui
     */
    public function execute(SalesOrder $salesOrder, ?int $confirmedBy, bool $overrideApproved = false): SalesOrder
    {
        return TransactionRetrier::run(function () use ($salesOrder, $confirmedBy, $overrideApproved): SalesOrder {
            /** @var SalesOrder $order */
            $order = SalesOrder::query()->whereKey($salesOrder->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($order->status, self::CONFIRMABLE_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'status' => [__('sales_orders.status_not_confirmable')],
                ]);
            }

            $order->loadMissing('items.product');

            if ($order->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => [__('sales_orders.items_required')],
                ]);
            }

            /** @var Customer $customer */
            $customer = Customer::query()->whereKey($order->customer_id)->lockForUpdate()->firstOrFail();

            $override = $overrideApproved || $order->credit_override_approved;

            $this->creditLimit->assertWithinLimit(
                customer: $customer,
                orderAmount: (string) $order->grand_total,
                overrideApproved: $override,
                excludeOrderId: $order->id,
            );

            if ($overrideApproved && ! $order->credit_override_approved) {
                $order->forceFill(['credit_override_approved' => true]);
            }

            $this->syncItemTaxLines($order);

            $this->reservations->reserveForOrder($order, $confirmedBy);

            $order->forceFill([
                'status' => SalesOrder::STATUS_CONFIRMED,
                'confirmed_by' => $confirmedBy,
                'confirmed_at' => Carbon::now(),
            ])->save();

            return $order;
        }, 'concurrency.conflict');
    }

    /**
     * Membatalkan SO dan melepas seluruh reservasi aktifnya. Ditolak bila SO sudah dikirim/selesai/dibatalkan.
     *
     * @throws ValidationException
     */
    public function cancel(SalesOrder $salesOrder): SalesOrder
    {
        return TransactionRetrier::run(function () use ($salesOrder): SalesOrder {
            /** @var SalesOrder $order */
            $order = SalesOrder::query()->whereKey($salesOrder->getKey())->lockForUpdate()->firstOrFail();

            if (in_array($order->status, self::CANCEL_BLOCKED_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'status' => [__('sales_orders.status_not_cancellable')],
                ]);
            }

            $this->reservations->releaseForOrder($order);

            $order->forceFill(['status' => SalesOrder::STATUS_CANCELLED])->save();

            return $order;
        }, 'concurrency.conflict');
    }

    /**
     * Menulis `tax_document_lines` per baris item yang punya grup pajak, memakai TaxCalculatorService
     * dan TaxRuleLookupService Track 1A. Sebelum menulis, baris lama dihapus agar sinkron ulang aman.
     */
    private function syncItemTaxLines(SalesOrder $order): void
    {
        $order->taxDocumentLines()->delete();

        $date = Carbon::parse($order->order_date);

        /** @var SalesOrderItem $item */
        foreach ($order->items as $item) {
            if ($item->tax_group_id === null) {
                continue;
            }

            $rules = $this->taxRules->activeRulesFor((int) $item->tax_group_id, $date)
                ->reject(fn (TaxRule $rule): bool => $rule->is_withholding)
                ->values();

            foreach ($rules as $rule) {
                $calc = $this->taxCalculator->calculate($rule, (float) $item->line_total - (float) $item->tax_amount);

                TaxDocumentLine::query()->create([
                    'branch_id' => $order->branch_id,
                    'company_id' => $order->company_id ?? 1,
                    'taxable_type' => $order->getMorphClass(),
                    'taxable_id' => $order->getKey(),
                    'taxable_item_type' => $item->getMorphClass(),
                    'taxable_item_id' => $item->getKey(),
                    'tax_rule_id' => $rule->id,
                    'account_id' => $rule->account_id,
                    'tax_type' => $rule->tax_type,
                    'is_withholding' => false,
                    'is_creditable' => $rule->is_creditable,
                    'transaction_currency' => $order->currency,
                    ...$calc,
                ]);
            }
        }
    }
}
