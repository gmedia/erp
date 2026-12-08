<?php

namespace App\Actions\Subscriptions;

use App\Actions\AccountingPosting\PostCustomerInvoiceJournalAction;
use App\Actions\Concerns\SnapshotsDocumentFx;
use App\Actions\Currency\ResolveExchangeRateAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Actions\Tax\SyncDocumentTaxLinesAction;
use App\Exceptions\ApiErrorException;
use App\Models\Currency;
use App\Models\CustomerInvoice;
use App\Models\CustomerSubscription;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\SubscriptionBillingRecord;
use App\Services\Currency\DocumentFxCalculator;
use App\Services\Currency\DocumentFxSnapshotService;
use App\Services\Sales\CustomerInvoiceNumberGenerator;
use App\Services\Subscriptions\SubscriptionAccountResolver;
use App\Services\Subscriptions\SubscriptionBillingCalculator;
use App\Services\Subscriptions\SubscriptionRevenueScheduleBuilder;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Penerbit faktur langganan idempoten (T4A-PR2b, #1090).
 *
 * Satu periode penagihan = satu `SubscriptionBillingRecord` (kunci `sub:{id}:{start}:{end}:{type}`) = satu
 * `CustomerInvoice`. Dijalankan dalam `TransactionRetrier` dengan kunci baris langganan; menjalankan ulang
 * mengembalikan rekaman yang ada tanpa faktur ganda.
 *
 * - `tax_percent` baris faktur diisi dari aturan PPN keluaran grup pajak paket SEBELUM
 *   `SyncDocumentTaxLinesAction`, sehingga total baris dan `document_tax_lines` identik.
 * - Valas: kurs komersial PSAK 10 lewat `SnapshotsDocumentFx` (Fase 2A).
 * - `auto_post_invoice`: status `sent` + `PostCustomerInvoiceJournalAction`; Faktur Pajak draf hanya bila ada
 *   `DocumentSequence` `faktur_pajak` aktif (tanpa itu faktur tetap terposting dan layak Faktur Pajak manual).
 * - Paket multi-bulan di muka (>= 2 bulan) dengan `recognize_deferred_revenue` dan akun `21310` terkonfigurasi:
 *   baris faktur dibukukan langsung ke `21310` (jurnal AR standar mengkredit liabilitas), lalu jadwal pengakuan
 *   bulanan dibuat; `RecognizeDeferredSubscriptionRevenueAction` memindahkannya ke `41200`.
 */
class GenerateSubscriptionInvoiceAction
{
    use SnapshotsDocumentFx;

    private const DEFAULT_PAYMENT_TERMS_DAYS = 30;

    private const MIN_DEFERRED_MONTHS = 2;

    /** @var list<string> */
    private const BILLABLE_STATUSES = ['active', 'trial'];

    public function __construct(
        private readonly SubscriptionBillingCalculator $calculator,
        private readonly SubscriptionAccountResolver $accounts,
        private readonly SubscriptionRevenueScheduleBuilder $schedules,
        private readonly CustomerInvoiceNumberGenerator $numbers,
        private readonly SyncDocumentTaxLinesAction $syncTaxLines,
        private readonly PostCustomerInvoiceJournalAction $postJournal,
        private readonly CreateSubscriptionTaxInvoiceAction $taxInvoices,
    ) {}

    public static function idempotencyKey(int $subscriptionId, string $start, string $end, string $type): string
    {
        return "sub:{$subscriptionId}:{$start}:{$end}:{$type}";
    }

    /**
     * Terbitkan faktur untuk periode yang jatuh tempo menurut `next_billing_date` instans yang diberikan pemanggil.
     * Bila setelah kunci baris ternyata periode itu sudah ditagih (pemanggil lain lebih dulu), rekaman yang ada
     * dikembalikan (`created = false`) dan tidak ada periode berikutnya yang ikut ditagih.
     */
    public function execute(CustomerSubscription $subscription, ?int $userId = null): SubscriptionInvoiceResult
    {
        $expectedStart = $subscription->next_billing_date->toDateString();

        try {
            return TransactionRetrier::run(
                fn (): SubscriptionInvoiceResult => $this->generate($subscription, $expectedStart, $userId),
                'concurrency.conflict',
            );
        } catch (Throwable $exception) {
            // Balapan pada kunci idempotensi: pemenang sudah menerbitkan faktur, kembalikan rekamannya.
            if (! $exception instanceof UniqueConstraintViolationException) {
                throw $exception;
            }

            $existing = $this->billedRecord($subscription->id, $expectedStart);

            if ($existing === null) {
                throw ApiErrorException::translated(409, 'concurrency.conflict', 'concurrency.conflict');
            }

            return new SubscriptionInvoiceResult($existing, false);
        }
    }

    /**
     * Catat kegagalan penagihan pada rekaman periode (tanpa faktur) agar satu langganan buruk tidak
     * menghentikan batch dan dapat dicoba ulang (`error_message`). Dipanggil di luar transaksi yang gagal.
     */
    public function recordFailure(CustomerSubscription $subscription, string $message): ?SubscriptionBillingRecord
    {
        $subscription->loadMissing('subscriptionPlan');
        $period = $this->calculator->period($subscription);

        if ($period === null) {
            return null;
        }

        $key = self::idempotencyKey($subscription->id, $period['period_start'], $period['period_end'], $period['billing_type']);

        /** @var SubscriptionBillingRecord $record */
        $record = SubscriptionBillingRecord::query()->firstOrNew(['idempotency_key' => $key]);

        if ($record->customer_invoice_id !== null) {
            return $record;
        }

        $record->fill([
            'company_id' => $subscription->company_id,
            'branch_id' => $subscription->branch_id,
            'customer_subscription_id' => $subscription->id,
            'billing_period_start' => $period['period_start'],
            'billing_period_end' => $period['period_end'],
            'period_start' => $period['period_start'],
            'period_end' => $period['period_end'],
            'amount' => $record->exists ? $record->amount : '0.00',
            'tax_amount' => $record->exists ? $record->tax_amount : '0.00',
            'discount_amount' => '0.00',
            'total' => $record->exists ? $record->total : '0.00',
            'status' => 'pending',
            'error_message' => mb_substr($message, 0, 1000),
        ])->save();

        return $record;
    }

    private function billedRecord(int $subscriptionId, string $periodStart): ?SubscriptionBillingRecord
    {
        return SubscriptionBillingRecord::query()
            ->where('customer_subscription_id', $subscriptionId)
            ->whereDate('billing_period_start', $periodStart)
            ->whereNotNull('customer_invoice_id')
            ->orderBy('id')
            ->first();
    }

    private function generate(CustomerSubscription $subscription, string $expectedStart, ?int $userId): SubscriptionInvoiceResult
    {
        /** @var CustomerSubscription $current */
        $current = CustomerSubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();

        if ($current->next_billing_date->toDateString() !== $expectedStart) {
            $existing = $this->billedRecord($current->id, $expectedStart);

            if ($existing === null) {
                throw ApiErrorException::translated(409, 'concurrency.conflict', 'concurrency.conflict');
            }

            return new SubscriptionInvoiceResult($existing, false);
        }

        $current->load(['subscriptionPlan.product', 'customer']);

        if (! in_array($current->status, self::BILLABLE_STATUSES, true)) {
            throw ApiErrorException::translated(422, 'subscription_billing.not_billable', 'subscription_billing.not_billable');
        }

        if ($current->branch_id === null) {
            throw ApiErrorException::translated(422, 'subscription.branch_required', 'subscription.branch_required');
        }

        $quote = $this->calculator->quote($current);

        if ($quote === null) {
            throw ApiErrorException::translated(422, 'subscription_billing.nothing_to_bill', 'subscription_billing.nothing_to_bill');
        }

        $key = self::idempotencyKey($current->id, $quote['period_start'], $quote['period_end'], $quote['billing_type']);
        $record = SubscriptionBillingRecord::query()->where('idempotency_key', $key)->lockForUpdate()->first();

        if ($record !== null && $record->customer_invoice_id !== null) {
            return new SubscriptionInvoiceResult($record, false);
        }

        $invoiceDate = Carbon::parse($quote['period_start']);
        $fiscalYear = $this->openFiscalYear($invoiceDate);
        app(AssertPeriodOpenForPostingAction::class)->execute($fiscalYear->id, $invoiceDate->toDateString());

        $deferralAccount = $this->deferralAccountId($current, $quote, $invoiceDate);
        $revenueAccountId = $deferralAccount ?? $this->accounts->revenue($current->subscriptionPlan, $invoiceDate->toDateString())->id;

        $invoice = $this->createInvoice($current, $quote, $fiscalYear, $revenueAccountId, $userId);

        $record ??= new SubscriptionBillingRecord(['idempotency_key' => $key]);
        $record->fill([
            'company_id' => $current->company_id,
            'branch_id' => $current->branch_id,
            'customer_subscription_id' => $current->id,
            'customer_invoice_id' => $invoice->id,
            'billing_period_start' => $quote['period_start'],
            'billing_period_end' => $quote['period_end'],
            'period_start' => $quote['period_start'],
            'period_end' => $quote['period_end'],
            'prorated_amount' => $quote['prorated_amount'],
            'amount' => $quote['net_amount'],
            'tax_amount' => (string) $invoice->tax_amount,
            'discount_amount' => '0.00',
            'total' => (string) $invoice->grand_total,
            'status' => 'pending',
            'error_message' => null,
            'billed_at' => now(),
        ])->save();

        if ($deferralAccount !== null) {
            $this->schedules->create(
                $record,
                $quote['net_amount'],
                $quote['months_per_cycle'],
                $quote['period_start'],
                $current->currency_id,
                (string) $invoice->exchange_rate,
            );
        }

        $this->postIfRequested($current, $invoice, $userId);
        $this->advance($current, $quote);

        return new SubscriptionInvoiceResult($record->refresh(), true);
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    private function createInvoice(
        CustomerSubscription $subscription,
        array $quote,
        FiscalYear $fiscalYear,
        int $revenueAccountId,
        ?int $userId,
    ): CustomerInvoice {
        $plan = $subscription->subscriptionPlan;
        $date = Carbon::parse($quote['period_start']);
        $paymentDays = (int) ($subscription->customer->payment_terms_days ?: self::DEFAULT_PAYMENT_TERMS_DAYS);

        $invoice = CustomerInvoice::query()->create([
            'invoice_number' => $this->numbers->next($subscription->company_id, $date),
            'customer_id' => $subscription->customer_id,
            'branch_id' => $subscription->branch_id,
            'fiscal_year_id' => $fiscalYear->id,
            'invoice_date' => $date->toDateString(),
            'due_date' => $date->copy()->addDays($paymentDays)->toDateString(),
            'currency' => $this->currencyCode($subscription),
            'subtotal' => $quote['net_amount'],
            'tax_amount' => '0.00',
            'discount_amount' => '0.00',
            'grand_total' => $quote['net_amount'],
            'amount_received' => '0.00',
            'credit_note_amount' => '0.00',
            'amount_due' => '0.00',
            'status' => 'draft',
            'notes' => $this->notes($subscription, $quote),
            'created_by' => $userId,
        ]);

        // tax_percent diisi SEBELUM sinkron pajak agar line_total item sama dengan document_tax_lines.
        $item = $invoice->items()->create([
            'product_id' => $plan->product_id,
            'account_id' => $revenueAccountId,
            'description' => $plan->name . ' (' . $quote['period_start'] . ' s.d. ' . $quote['period_end'] . ')',
            'quantity' => $quote['line_quantity'],
            'unit_id' => $plan->product->unit_id,
            'unit_price' => $quote['line_unit_price'],
            'discount_percent' => '0.00',
            'tax_percent' => $quote['tax_percent'],
            'line_total' => $quote['total'],
        ]);

        if ($plan->tax_group_id !== null && bccomp($quote['tax_percent'], '0', 2) > 0) {
            // Kurs diresolusi SEBELUM sinkron pajak agar tax_document_lines (tax_exchange_rate, dpp_idr, tax_amount_idr) terkonversi.
            $taxExchangeRate = $this->taxExchangeRate($subscription, $date);
            $this->syncTaxLines->execute($invoice, (int) $plan->tax_group_id, $date->toDateString(), $taxExchangeRate);
            $invoice->refresh();

            // Satu baris: total baris = grand total hasil sinkron pajak (paritas persis dengan document_tax_lines).
            $item->forceFill(['line_total' => (string) $invoice->grand_total])->save();
        }

        $invoice->forceFill($this->fxSnapshot(
            $invoice,
            (string) $invoice->subtotal,
            (string) $invoice->tax_amount,
            (string) $invoice->grand_total,
        ))->save();

        return $invoice->refresh();
    }

    /**
     * Kurs untuk baris pajak: IDR = 1. Valas memakai Kurs Pajak KMK bila tersedia pada tanggal faktur, selain itu kurs
     * komersial PSAK 10 (fail-closed 422 bila keduanya tidak ada). Kurs komersial header tetap lewat fxSnapshot().
     */
    private function taxExchangeRate(CustomerSubscription $subscription, Carbon $date): string
    {
        $currency = $this->currencyCode($subscription);

        if ($currency === Currency::BASE_IDR) {
            return '1.000000';
        }

        // company_id nullable: jangan di-cast ke 0 agar company diturunkan dari branch_id (konsisten dengan fxSnapshot()).
        $branchId = $subscription->branch_id !== null ? (int) $subscription->branch_id : null;
        $companyId = $subscription->company_id !== null ? (int) $subscription->company_id : null;

        $kmk = app(ResolveExchangeRateAction::class)->resolveRecord(
            $currency,
            Currency::BASE_IDR,
            ExchangeRate::TYPE_TAX_KMK,
            $date,
            $branchId,
            $companyId,
        );

        if ($kmk !== null) {
            return DocumentFxCalculator::validatedRateOrFail((string) $kmk->rate, $currency, $date);
        }

        return app(DocumentFxSnapshotService::class)->resolveRate(
            $currency,
            $date->toDateString(),
            $branchId,
            $companyId,
            null,
        );
    }

    private function postIfRequested(CustomerSubscription $subscription, CustomerInvoice $invoice, ?int $userId): void
    {
        if (! $subscription->auto_post_invoice) {
            return;
        }

        // `saving` menolkan amount_due untuk draf; saat dikirim, saldo tertagih = grand_total.
        $invoice->forceFill([
            'status' => 'sent',
            'sent_by' => $userId,
            'sent_at' => now(),
            'amount_due' => (string) $invoice->grand_total,
        ])->save();

        $this->postJournal->execute($invoice->refresh());
        $this->taxInvoices->execute($invoice->refresh(), $userId);
    }

    /**
     * Akun `21310` bila tagihan ini harus ditangguhkan; null bila diakui langsung ke pendapatan.
     *
     * @param  array<string, mixed>  $quote
     */
    private function deferralAccountId(CustomerSubscription $subscription, array $quote, Carbon $date): ?int
    {
        if (! $subscription->recognize_deferred_revenue
            || $quote['billing_type'] !== SubscriptionBillingCalculator::TYPE_RECURRING
            || $quote['months_per_cycle'] < self::MIN_DEFERRED_MONTHS
            || bccomp($quote['net_amount'], '0', 2) <= 0) {
            return null;
        }

        return $this->accounts->deferredOrNull($date->toDateString())?->id;
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    private function advance(CustomerSubscription $subscription, array $quote): void
    {
        $subscription->next_billing_date = $quote['next_billing_date'];

        if ($subscription->status === 'trial') {
            $subscription->status = 'active';
        }

        if ($subscription->end_date !== null && $quote['next_billing_date'] > $subscription->end_date->toDateString()) {
            $subscription->status = 'expired';
        }

        $subscription->save();
    }

    private function openFiscalYear(Carbon $date): FiscalYear
    {
        $fiscalYear = FiscalYear::query()
            ->open()
            ->whereDate('start_date', '<=', $date->toDateString())
            ->whereDate('end_date', '>=', $date->toDateString())
            ->first();

        if ($fiscalYear === null) {
            throw ApiErrorException::translated(422, 'subscription_billing.fiscal_year_missing', 'subscription_billing.fiscal_year_missing', ['date' => $date->toDateString()]);
        }

        return $fiscalYear;
    }

    private function currencyCode(CustomerSubscription $subscription): string
    {
        if ($subscription->currency_id === null) {
            return Currency::BASE_IDR;
        }

        return strtoupper((string) (Currency::query()->whereKey($subscription->currency_id)->value('code') ?? Currency::BASE_IDR));
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    private function notes(CustomerSubscription $subscription, array $quote): string
    {
        return sprintf('Langganan %s, periode %s s.d. %s', $subscription->subscription_number, $quote['period_start'], $quote['period_end']);
    }
}
