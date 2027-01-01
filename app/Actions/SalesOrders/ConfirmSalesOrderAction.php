<?php

namespace App\Actions\SalesOrders;

use App\Models\Customer;
use App\Models\SalesOrder;
use App\Models\SalesOrderBillingMilestone;
use App\Models\SalesOrderItem;
use App\Models\TaxDocumentLine;
use App\Models\TaxRule;
use App\Services\StockReservationService;
use App\Services\Tax\TaxCalculatorService;
use App\Services\Tax\TaxRuleLookupService;
use App\Support\Database\TransactionRetrier;
use App\Support\SalesOrders\SalesBackorderSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Konfirmasi SO (blueprint §3.3 #1–2) dan pembatalannya.
 *
 * Seluruh langkah berjalan dalam satu transaksi dengan urutan kunci yang tetap:
 *   1. `sales_orders` (lockForUpdate)  2. `customers` (lockForUpdate, serialisasi batas kredit)
 *   3. produk & reservasi (dikunci oleh StockReservationService, urut product_id, warehouse_id).
 *  Dua konfirmasi serentak untuk pelanggan yang sama tidak bisa lolos batas kredit bersamaan.
 */
class ConfirmSalesOrderAction
{
    private const MONEY_SCALE = 2;

    private const RATIO_SCALE = 4;

    private const PURCHASE_TAX_TYPE = 'ppn_input';

    private const CONFIRMABLE_STATUSES = [
        SalesOrder::STATUS_DRAFT,
        SalesOrder::STATUS_PENDING_APPROVAL,
    ];

    /** @var list<string> */
    private const CANCEL_BLOCKED_STATUSES = [
        SalesOrder::STATUS_PARTIALLY_DELIVERED,
        SalesOrder::STATUS_DELIVERED,
        SalesOrder::STATUS_PARTIALLY_BILLED,
        SalesOrder::STATUS_COMPLETED,
        SalesOrder::STATUS_CANCELLED,
    ];

    public function __construct(
        private readonly CheckCustomerCreditLimitAction $creditLimit,
        private readonly StockReservationService $reservations,
        private readonly TaxRuleLookupService $taxRules,
        private readonly TaxCalculatorService $taxCalculator,
        private readonly ResolveDefaultRevenueAccountAction $defaultRevenueAccount,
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

            $order->loadMissing('items.product', 'branch');

            if ($order->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => [__('sales_orders.items_required')],
                ]);
            }

            $this->fillRevenueAccounts($order);

            /** @var Customer $customer */
            $customer = Customer::query()->whereKey($order->customer_id)->lockForUpdate()->firstOrFail();

            $override = $overrideApproved || $order->credit_override_approved;

            $this->creditLimit->assertWithinLimit(
                customer: $customer,
                orderAmount: (string) $order->grand_total,
                overrideApproved: $override,
                excludeOrderId: $order->id,
                lock: true,
            );

            if ($overrideApproved && ! $order->credit_override_approved) {
                $order->forceFill(['credit_override_approved' => true]);
            }

            $this->syncItemTaxLines($order);

            $companyId = $order->company_id ?? $order->branch->company_id;

            $this->reservations->reserveForOrder(
                $order,
                $confirmedBy,
                SalesBackorderSettings::enabled($companyId !== null ? (int) $companyId : null),
            );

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

            if (in_array($order->status, self::CANCEL_BLOCKED_STATUSES, true)
                || bccomp((string) $order->billed_amount, '0', self::MONEY_SCALE) > 0) {
                throw ValidationException::withMessages([
                    'status' => [__('sales_orders.status_not_cancellable')],
                ]);
            }

            $this->reservations->releaseForOrder($order);

            // Termin yang belum ditagih ikut dibatalkan agar tidak bisa ditagih setelah SO batal.
            $order->billingMilestones()
                ->where('status', SalesOrderBillingMilestone::STATUS_PENDING)
                ->lockForUpdate()
                ->get()
                ->each(fn (SalesOrderBillingMilestone $milestone) => $milestone->forceFill([
                    'status' => SalesOrderBillingMilestone::STATUS_CANCELLED,
                ])->save());

            $order->forceFill(['status' => SalesOrder::STATUS_CANCELLED])->save();

            return $order;
        }, 'concurrency.conflict');
    }

    /**
     * Baris tanpa akun pendapatan mendapat akun bawaan, supaya kekurangannya ditolak di sini dan bukan setelah
     * barang dikirim. Termin milestone ditagih ke akun baris pertama yang terisi, jadi pilihan itu tidak diubah.
     *
     * @throws ValidationException 422 bila akun bawaan tidak tersedia di bagan akun yang berlaku
     */
    private function fillRevenueAccounts(SalesOrder $order): void
    {
        $missing = $order->items->whereNull('account_id');
        $usesChosenAccount = $order->billing_mode === SalesOrder::BILLING_MODE_MILESTONE
            && $missing->count() < $order->items->count();

        if ($missing->isEmpty() || $usesChosenAccount) {
            return;
        }

        $account = $this->defaultRevenueAccount->execute($order->order_date->toDateString());

        if ($account === null) {
            throw ValidationException::withMessages([
                'items' => [__('sales_orders.revenue_account_missing', ['code' => ResolveDefaultRevenueAccountAction::ACCOUNT_CODE])],
            ]);
        }

        $missing->each(fn (SalesOrderItem $item) => $item->update(['account_id' => $account->id]));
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

            $rules = $this->salesVatRules($item, $date);

            // Basis komersial (sebelum pajak) dihitung langsung dari kuantitas × harga × diskon, bukan
            // `line_total - tax_amount`: untuk inklusif, selisih itu sudah memuat pajak sehingga
            // TaxCalculatorService akan membagi `(1 + multiplier × rate)` dua kali.
            $commercial = $this->commercialBase($item);

            foreach ($rules as $rule) {
                $effectiveRule = $this->withEffectiveInclusive($rule, (bool) $item->is_tax_inclusive);
                $calc = $this->taxCalculator->calculate($effectiveRule, $commercial);

                TaxDocumentLine::query()->create([
                    'branch_id' => $order->branch_id,
                    'company_id' => $order->company_id,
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

    /**
     * Aturan PPN penjualan (non-withholding, bukan `ppn_input`) yang berlaku pada tanggal SO.
     * `tax_rule_id` eksplisit diutamakan bila masih termasuk aturan aktif sisi penjualan
     * (selaras `StoreSalesQuotationAction::resolveTaxRule()`); selain itu `ppn_output` pertama.
     *
     * @return Collection<int, TaxRule>
     */
    private function salesVatRules(SalesOrderItem $item, Carbon $date): Collection
    {
        $rules = $this->taxRules->activeRulesFor((int) $item->tax_group_id, $date)
            ->reject(fn (TaxRule $rule): bool => $rule->is_withholding || $rule->tax_type === self::PURCHASE_TAX_TYPE)
            ->sortBy(fn (TaxRule $rule): int => $rule->tax_type === 'ppn_output' ? 0 : 1)
            ->values();

        if ($item->tax_rule_id !== null) {
            $explicit = $rules->firstWhere('id', (int) $item->tax_rule_id);

            if ($explicit !== null) {
                return new Collection([$explicit]);
            }
        }

        return $rules;
    }

    /**
     * Basis komersial baris: quantity × unit_price × (1 - discount_percent / 100), skala 2 desimal.
     */
    private function commercialBase(SalesOrderItem $item): string
    {
        $gross = bcmul((string) $item->quantity, (string) $item->unit_price, self::MONEY_SCALE);
        $discountFactor = bcsub('1', bcdiv((string) ($item->discount_percent ?? '0'), '100', self::RATIO_SCALE), self::RATIO_SCALE);

        return bcmul($gross, $discountFactor, self::MONEY_SCALE);
    }

    /**
     * Bila item ditandai inklusif tetapi aturan tidak, gunakan salinan aturan yang inklusif agar
     * TaxCalculatorService memakai rumus inklusif. Model asli tidak dimodifikasi.
     */
    private function withEffectiveInclusive(TaxRule $rule, bool $itemInclusive): TaxRule
    {
        $effectiveInclusive = (bool) $rule->is_inclusive || $itemInclusive;

        if ((bool) $rule->is_inclusive === $effectiveInclusive) {
            return $rule;
        }

        $clone = clone $rule;
        $clone->is_inclusive = true;

        return $clone;
    }
}
