<?php

declare(strict_types=1);

namespace App\Actions\PaymentGateway;

use App\Actions\AccountingPosting\PostArReceiptJournalAction;
use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\ArReceipts\SyncArReceiptAllocationsAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\DTOs\PaymentGateway\GatewayStatusInquiryResult;
use App\Models\Account;
use App\Models\ArReceipt;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\PaymentWebhookEvent;
use App\Services\Currency\DocumentFxCalculator;
use App\Support\Database\TransactionRetrier;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pintu mutasi status `PaymentIntent` dari webhook, inkuiri, dan replay (T5B-PG-PR5, #1210).
 *
 * Seluruh proses berjalan di satu transaksi dengan urutan kunci deterministik
 * `PaymentIntent` -> `CustomerInvoice`. Pembayaran nyata tidak pernah ditolak: bila periode/COA belum
 * siap, nominal disimpan dan intent dikarantina (`late_period_review`) tanpa exception agar penyedia
 * tidak mengulang webhook tanpa henti.
 */
class SettlePaymentIntentAction
{
    private const SETTLED_STATUSES = [
        PaymentIntent::STATUS_SUCCEEDED,
        PaymentIntent::STATUS_PARTIALLY_PAID,
        PaymentIntent::STATUS_OVERPAID_SETTLED,
    ];

    private const OPEN_STATUSES = [
        PaymentIntent::STATUS_CREATED,
        PaymentIntent::STATUS_AWAITING_PAYMENT,
    ];

    private const AMOUNT_PATTERN = '/\A\d{1,13}(\.\d{1,2})?\z/';

    public function __construct(
        private readonly ResolveEffectivePostingDateAction $resolvePostingDate,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly SyncArReceiptAllocationsAction $syncAllocations,
        private readonly PostArReceiptJournalAction $postReceiptJournal,
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly DocumentFxCalculator $fx,
    ) {}

    /**
     * @param  string  $status  salah satu konstanta GatewayStatusInquiryResult::STATUS_*
     * @param  int|null  $webhookEventId  baris `payment_webhook_events` yang ikut ditandai hasilnya
     */
    public function execute(
        int $intentId,
        string $status,
        string $paidGrossAmount = '0.00',
        string $gatewayFeeAmount = '0.00',
        ?CarbonInterface $paidAt = null,
        ?int $webhookEventId = null,
    ): PaymentIntent {
        /** @var PaymentIntent $intent */
        $intent = TransactionRetrier::run(function () use ($intentId, $status, $paidGrossAmount, $gatewayFeeAmount, $paidAt, $webhookEventId): PaymentIntent {
            $intent = PaymentIntent::query()->whereKey($intentId)->lockForUpdate()->firstOrFail();
            $invoice = $intent->customer_invoice_id === null
                ? null
                : CustomerInvoice::query()->whereKey($intent->customer_invoice_id)->lockForUpdate()->first();

            if ($intent->ar_receipt_id !== null || in_array($intent->status, self::SETTLED_STATUSES, true)) {
                $this->markEvent($webhookEventId, $intent, PaymentWebhookEvent::STATUS_IGNORED_DUPLICATE);

                return $intent;
            }

            if ($status !== GatewayStatusInquiryResult::STATUS_PAID) {
                return $this->applyNonPaidStatus($intent, $status, $webhookEventId);
            }

            return $this->settlePaid($intent, $invoice, $paidGrossAmount, $gatewayFeeAmount, $paidAt, $webhookEventId);
        });

        return $intent->refresh();
    }

    /**
     * Replay satu klik untuk intent `late_period_review` memakai nominal yang sudah tersimpan.
     */
    public function replay(PaymentIntent $intent): PaymentIntent
    {
        return $this->execute(
            $intent->id,
            GatewayStatusInquiryResult::STATUS_PAID,
            (string) $intent->paid_gross_amount,
            (string) $intent->gateway_fee_amount,
            $intent->paid_at,
        );
    }

    private function applyNonPaidStatus(PaymentIntent $intent, string $status, ?int $webhookEventId): PaymentIntent
    {
        $target = match ($status) {
            GatewayStatusInquiryResult::STATUS_EXPIRED => PaymentIntent::STATUS_EXPIRED,
            GatewayStatusInquiryResult::STATUS_FAILED => PaymentIntent::STATUS_FAILED,
            GatewayStatusInquiryResult::STATUS_CANCELLED => PaymentIntent::STATUS_CANCELLED,
            default => null,
        };

        if ($target !== null && in_array($intent->status, self::OPEN_STATUSES, true)) {
            $intent->forceFill(['status' => $target]);

            if ($target === PaymentIntent::STATUS_CANCELLED) {
                $intent->cancelled_at = now();
            }

            $intent->save();
        }

        $this->markEvent($webhookEventId, $intent, PaymentWebhookEvent::STATUS_PROCESSED);

        return $intent;
    }

    private function settlePaid(
        PaymentIntent $intent,
        ?CustomerInvoice $invoice,
        string $paidGrossAmount,
        string $gatewayFeeAmount,
        ?CarbonInterface $paidAt,
        ?int $webhookEventId,
    ): PaymentIntent {
        $gross = $this->normalizeAmount($paidGrossAmount);
        $fee = $this->normalizeAmount($gatewayFeeAmount);

        if ($gross === null || $fee === null || bccomp($gross, '0.00', 2) <= 0 || bccomp($fee, $gross, 2) > 0) {
            $this->markEvent($webhookEventId, $intent, PaymentWebhookEvent::STATUS_FAILED_RETRYABLE, 'invalid_paid_amount');

            return $intent;
        }

        $config = PaymentGatewayConfig::query()->findOrFail($intent->payment_gateway_config_id);
        $paidAtResolved = $paidAt ?? $intent->paid_at ?? now();

        $effectiveDate = $this->resolvePostingDate->execute($paidAtResolved, (int) $intent->company_id);
        $accounts = $effectiveDate === null ? null : $this->resolveAccounts($config, $effectiveDate);

        $intent->forceFill([
            'paid_gross_amount' => $gross,
            'gateway_fee_amount' => $fee,
            'net_settled_amount' => bcsub($gross, $fee, 2),
            'paid_at' => $paidAtResolved,
        ]);

        // Fail-closed tanpa kehilangan uang: nominal tersimpan, GL ditunda sampai periode/COA siap.
        if ($effectiveDate === null || $accounts === null) {
            $intent->status = PaymentIntent::STATUS_LATE_PERIOD_REVIEW;
            $intent->save();
            $this->markEvent($webhookEventId, $intent, PaymentWebhookEvent::STATUS_QUARANTINED_PERIOD_CLOSED);

            return $intent;
        }

        // Snapshot surcharge saat intent diterbitkan; perubahan setting admin di tengah jalan tidak boleh memengaruhinya.
        $surcharge = bcadd((string) $intent->customer_surcharge_amount, '0', 2);
        $recognizedSurcharge = bccomp($gross, $surcharge, 2) > 0 ? $surcharge : $gross;
        $principalPaid = bccomp($gross, $surcharge, 2) > 0 ? bcsub($gross, $surcharge, 2) : '0.00';

        $receipt = null;
        $finalStatus = PaymentIntent::STATUS_PARTIALLY_PAID;

        if (bccomp($principalPaid, '0.00', 2) > 0) {
            [$receipt, $finalStatus] = $this->bookReceipt($intent, $invoice, $accounts['clearing'], $principalPaid, $effectiveDate, $paidAtResolved);
        }

        $recoveryBase = bccomp($recognizedSurcharge, '0.00', 2) > 0
            ? $this->fx->toBaseAmount($recognizedSurcharge, (string) $intent->exchange_rate)
            : '0.00';
        $feeBase = bccomp($fee, '0.00', 2) > 0
            ? $this->fx->toBaseAmount($fee, (string) $intent->exchange_rate)
            : '0.00';

        // Satu jurnal berimbang untuk pemulihan surcharge dan beban MDR penyedia.
        $feeEntry = $this->postFeeJournal($intent, $effectiveDate, $accounts['clearing'], $accounts['fee'], $recoveryBase, $feeBase);

        $intent->forceFill([
            'status' => $finalStatus,
            'ar_receipt_id' => $receipt?->id,
            'fee_journal_entry_id' => $feeEntry?->id,
        ])->save();

        $this->markEvent($webhookEventId, $intent, PaymentWebhookEvent::STATUS_PROCESSED);
        $this->releaseQuarantinedEvents($intent);

        return $intent;
    }

    /**
     * Event yang sempat dikarantina menjadi `processed` setelah replay berhasil dibukukan.
     */
    private function releaseQuarantinedEvents(PaymentIntent $intent): void
    {
        DB::table('payment_webhook_events')
            ->where('payment_intent_id', $intent->id)
            ->where('processing_status', PaymentWebhookEvent::STATUS_QUARANTINED_PERIOD_CLOSED)
            ->update(['processing_status' => PaymentWebhookEvent::STATUS_PROCESSED, 'processed_at' => now(), 'updated_at' => now()]);
    }

    /**
     * @return array{0: ArReceipt, 1: string} penerimaan dan status akhir intent
     */
    private function bookReceipt(
        PaymentIntent $intent,
        ?CustomerInvoice $invoice,
        Account $clearing,
        string $principalPaid,
        string $effectiveDate,
        CarbonInterface $paidAt,
    ): array {
        $amountDue = $this->collectibleAmount($invoice);
        $allocated = bccomp($principalPaid, $amountDue, 2) > 0 ? $amountDue : $principalPaid;
        $allocations = bccomp($allocated, '0.00', 2) > 0 && $invoice !== null
            ? [['customer_invoice_id' => $invoice->id, 'allocated_amount' => $allocated]]
            : [];

        $finalStatus = match (true) {
            $allocations === [] => PaymentIntent::STATUS_OVERPAID_SETTLED,
            bccomp($principalPaid, $amountDue, 2) < 0 => PaymentIntent::STATUS_PARTIALLY_PAID,
            bccomp($principalPaid, $amountDue, 2) === 0 => PaymentIntent::STATUS_SUCCEEDED,
            default => PaymentIntent::STATUS_OVERPAID_SETTLED,
        };

        $fiscalYearId = FiscalYear::query()
            ->open()
            ->whereHas('activeCoaVersion')
            ->where('start_date', '<=', $effectiveDate)
            ->where('end_date', '>=', $effectiveDate)
            ->value('id');

        $notes = 'Pembayaran online ' . $intent->merchant_reference . ', dibayar ' . $paidAt->format('Y-m-d H:i:s');

        $receipt = new ArReceipt([
            'branch_id' => $intent->branch_id,
            'customer_id' => $intent->customer_id,
            'fiscal_year_id' => $fiscalYearId,
            'receipt_date' => $effectiveDate,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $clearing->id,
            'currency' => $intent->currency,
            'exchange_rate' => $intent->exchange_rate,
            'total_amount' => $principalPaid,
            'reference' => $intent->merchant_reference,
            'status' => 'confirmed',
            'notes' => $notes,
            'confirmed_at' => now(),
        ]);
        $receipt->company_id = $intent->company_id;
        $receipt->save();
        $receipt->update(['receipt_number' => $this->nextReceiptNumber()]);

        $this->syncAllocations->execute($receipt, $allocations);
        $this->postReceiptJournal->execute($receipt->refresh());

        return [$receipt, $finalStatus];
    }

    /**
     * Sisa tagihan yang masih boleh dialokasikan; faktur void/cancelled/draft/paid = 0.00.
     */
    private function collectibleAmount(?CustomerInvoice $invoice): string
    {
        if ($invoice === null || in_array($invoice->status, ['draft', 'cancelled', 'void', 'paid'], true)) {
            return '0.00';
        }

        $due = bcadd((string) $invoice->amount_due, '0', 2);

        return bccomp($due, '0.00', 2) > 0 ? $due : '0.00';
    }

    /**
     * @return array{clearing: Account, fee: Account}|null null bila ada akun tanpa padanan daun aktif
     */
    private function resolveAccounts(PaymentGatewayConfig $config, string $effectiveDate): ?array
    {
        try {
            $clearing = $this->resolveControlAccount->resolveLeafCounterpart(Account::query()->findOrFail($config->clearing_account_id), $effectiveDate);
            $fee = $this->resolveControlAccount->resolveLeafCounterpart(Account::query()->findOrFail($config->fee_expense_account_id), $effectiveDate);
            // Akun kontrol piutang diposting oleh PostArReceiptJournalAction; pastikan ada sebelum receipt dibuat.
            $arAccount = $this->resolveControlAccount->execute(PostArReceiptJournalAction::AR_CONTROL_ACCOUNT_CODE, $effectiveDate);

            // Akun kontrol yang masih punya anak tidak bisa diposting: karantina, bukan crash 422.
            if ($arAccount->children()->exists()) {
                return null;
            }
        } catch (ValidationException) {
            return null;
        }

        return $clearing === null || $fee === null ? null : ['clearing' => $clearing, 'fee' => $fee];
    }

    private function postFeeJournal(
        PaymentIntent $intent,
        string $effectiveDate,
        Account $clearing,
        Account $fee,
        string $recoveryBase,
        string $feeBase,
    ): ?JournalEntry {
        $lines = [];

        if (bccomp($recoveryBase, '0.00', 2) > 0) {
            $memo = 'Pemulihan biaya layanan ' . $intent->merchant_reference;
            $lines[] = ['account_id' => $clearing->id, 'debit' => $recoveryBase, 'credit' => 0, 'memo' => $memo];
            $lines[] = ['account_id' => $fee->id, 'debit' => 0, 'credit' => $recoveryBase, 'memo' => $memo];
        }

        if (bccomp($feeBase, '0.00', 2) > 0) {
            $memo = 'Biaya payment gateway ' . $intent->merchant_reference;
            $lines[] = ['account_id' => $fee->id, 'debit' => $feeBase, 'credit' => 0, 'memo' => $memo];
            $lines[] = ['account_id' => $clearing->id, 'debit' => 0, 'credit' => $feeBase, 'memo' => $memo];
        }

        if ($lines === []) {
            return null;
        }

        return $this->createJournalEntry->execute([
            'entry_date' => $effectiveDate,
            'reference' => $intent->merchant_reference,
            'description' => 'Biaya & pemulihan payment gateway ' . $intent->merchant_reference,
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => PaymentIntent::class,
            'source_id' => $intent->id,
            'branch_id' => $intent->branch_id,
            'company_id' => $intent->company_id,
            'lines' => $lines,
        ]);
    }

    /**
     * Format & urutan sama dengan `ArReceiptController` (RCV-{tahun}-{6 digit}); bentrok nomor
     * (unique index) diulang oleh TransactionRetrier terluar.
     */
    private function nextReceiptNumber(): string
    {
        $prefix = 'RCV-' . now()->format('Y') . '-';

        $last = ArReceipt::query()
            ->where('receipt_number', 'like', $prefix . '%')
            ->pluck('receipt_number')
            ->map(fn ($value): int => (int) substr((string) $value, strlen($prefix)))
            ->max() ?? 0;

        return $prefix . str_pad((string) ($last + 1), 6, '0', STR_PAD_LEFT);
    }

    private function normalizeAmount(string $amount): ?string
    {
        $trimmed = trim($amount);

        return preg_match(self::AMOUNT_PATTERN, $trimmed) === 1 ? bcadd($trimmed, '0', 2) : null;
    }

    private function markEvent(?int $eventId, PaymentIntent $intent, string $status, ?string $error = null): void
    {
        if ($eventId === null) {
            return;
        }

        DB::table('payment_webhook_events')->where('id', $eventId)->update([
            'payment_intent_id' => $intent->id,
            'processing_status' => $status,
            'error_message' => $error,
            'processed_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
