<?php

namespace App\Actions\CustomerDownPayments;

use App\Actions\AccountingPosting\PostCustomerDownPaymentAllocationJournalAction;
use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\CustomerDownPayments\Concerns\LocksCustomerDownPayment;
use App\Exceptions\ApiErrorException;
use App\Models\CustomerDownPayment;
use App\Models\CustomerDownPaymentAllocation;
use App\Models\CustomerInvoice;
use App\Services\Currency\DocumentFxSnapshotService;
use App\Support\Accounting\BcMath;
use App\Support\Database\TransactionRetrier;

/**
 * Memakai uang muka untuk faktur pelanggan dan membalik pemakaiannya (#2097).
 *
 * Kunci selalu diambil berurutan: uang muka, lalu faktur. Keduanya harus menjadi query pertama di dalam transaksi, karena
 * SELECT biasa sebelum kunci membuat jumlah alokasi terbaca dari snapshot lama.
 */
class CustomerDownPaymentAllocationWorkflowAction
{
    use LocksCustomerDownPayment;

    /** Status faktur yang bisa menerima uang muka. */
    public const OPEN_INVOICE_STATUSES = ['sent', 'partially_paid', 'overdue'];

    private const APPLICABLE_STATUSES = [
        CustomerDownPayment::STATUS_CONFIRMED,
        CustomerDownPayment::STATUS_PARTIALLY_APPLIED,
    ];

    public function __construct(
        private readonly PostCustomerDownPaymentAllocationJournalAction $postJournal,
        private readonly ReverseDocumentJournalAction $reverseJournal,
    ) {}

    /**
     * @param  int|float|string  $amount  nilai bruto, yaitu turunnya sisa faktur
     * @param  string|null  $applicationDate  null = hari ini
     *
     * @throws ApiErrorException 422 bila uang muka atau faktur tidak memenuhi syarat, atau nilainya melebihi batas
     */
    public function apply(
        CustomerDownPayment $downPayment,
        int $customerInvoiceId,
        int|float|string $amount,
        ?string $applicationDate,
        ?string $notes,
        ?int $userId,
    ): CustomerDownPaymentAllocation {
        $amount = BcMath::round(BcMath::normalizeDecimalString($amount) ?? '0', 2);
        $applicationDate ??= now()->toDateString();

        return TransactionRetrier::run(function () use ($downPayment, $customerInvoiceId, $amount, $applicationDate, $notes, $userId): CustomerDownPaymentAllocation {
            $locked = $this->lockDownPayment($downPayment);
            $invoice = $this->lockInvoice($customerInvoiceId);

            $this->assertDocumentsMatch($locked, $invoice);
            $this->assertApplicationDate($locked, $invoice, $applicationDate);
            $this->assertWithinBalances($locked, $invoice, $amount);
            [$netAmount, $taxAmount] = $this->splitAmount($locked, $amount);
            $this->assertWithinInvoiceVat($invoice, $taxAmount);

            $allocation = CustomerDownPaymentAllocation::query()->create([
                'company_id' => $locked->company_id,
                'customer_down_payment_id' => $locked->id,
                'customer_invoice_id' => $invoice->id,
                'application_date' => $applicationDate,
                'amount' => $amount,
                'net_amount' => $netAmount,
                'tax_amount' => $taxAmount,
                'notes' => $notes,
                'created_by' => $userId,
            ]);
            $this->postJournal->execute($allocation);
            $this->refreshBalances($locked, $invoice);

            return $allocation;
        }, 'concurrency.conflict');
    }

    /**
     * @throws ApiErrorException 422 bila pemakaian sudah dibalik
     */
    public function reverse(
        CustomerDownPayment $downPayment,
        CustomerDownPaymentAllocation $allocation,
        string $reason,
        ?int $userId,
    ): CustomerDownPaymentAllocation {
        return TransactionRetrier::run(function () use ($downPayment, $allocation, $reason, $userId): CustomerDownPaymentAllocation {
            $lockedDownPayment = $this->lockDownPayment($downPayment);
            $invoice = $this->lockInvoice($allocation->customer_invoice_id);
            $locked = $lockedDownPayment->allocations()->whereKey($allocation->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== CustomerDownPaymentAllocation::STATUS_ACTIVE) {
                throw ApiErrorException::translated(
                    422,
                    'customer_down_payment.allocation_already_reversed',
                    'customer_down_payment.allocation_already_reversed',
                );
            }

            $today = now()->toDateString();
            $reversal = $this->reverseJournal->execute(
                $locked,
                (string) $lockedDownPayment->dp_number,
                'Customer Down Payment Application',
                $today,
            );
            $locked->update([
                'status' => CustomerDownPaymentAllocation::STATUS_REVERSED,
                'reversal_date' => $today,
                'reversal_journal_entry_id' => $reversal?->id,
                'reversal_reason' => $reason,
                'reversed_by' => $userId,
                'reversed_at' => now(),
            ]);
            $this->refreshBalances($lockedDownPayment, $invoice);

            return $locked;
        }, 'concurrency.conflict');
    }

    private function lockInvoice(int $customerInvoiceId): CustomerInvoice
    {
        return CustomerInvoice::query()->whereKey($customerInvoiceId)->lockForUpdate()->firstOrFail();
    }

    private function assertDocumentsMatch(CustomerDownPayment $downPayment, CustomerInvoice $invoice): void
    {
        if (! in_array($downPayment->status, self::APPLICABLE_STATUSES, true)) {
            throw ApiErrorException::translated(422, 'customer_down_payment.not_applicable', 'customer_down_payment.not_applicable');
        }

        // Selisih kurs saat uang muka valas dipakai belum diputuskan: pendapatan atau laba rugi kurs (#2097).
        if (! DocumentFxSnapshotService::isBase($downPayment->currency)) {
            throw ApiErrorException::translated(
                422,
                'customer_down_payment.foreign_currency_not_supported',
                'customer_down_payment.foreign_currency_not_supported',
            );
        }

        // Faktur lama tanpa `company_id` milik perusahaan default.
        $invoiceCompanyId = $invoice->company_id ?? CustomerInvoice::defaultCompanyId();

        if ((int) $invoice->customer_id !== $downPayment->customer_id || $invoiceCompanyId !== $downPayment->company_id) {
            throw ApiErrorException::translated(
                422,
                'customer_down_payment.invoice_customer_mismatch',
                'customer_down_payment.invoice_customer_mismatch',
            );
        }

        if (strtoupper($invoice->currency) !== strtoupper($downPayment->currency)) {
            throw ApiErrorException::translated(
                422,
                'customer_down_payment.invoice_currency_mismatch',
                'customer_down_payment.invoice_currency_mismatch',
                ['currency' => $downPayment->currency],
            );
        }

        if (! in_array($invoice->status, self::OPEN_INVOICE_STATUSES, true)) {
            throw ApiErrorException::translated(422, 'customer_down_payment.invoice_not_open', 'customer_down_payment.invoice_not_open');
        }
    }

    private function assertApplicationDate(CustomerDownPayment $downPayment, CustomerInvoice $invoice, string $applicationDate): void
    {
        $earliest = max($downPayment->dp_date->toDateString(), $invoice->invoice_date->toDateString());
        $today = now()->toDateString();

        if ($applicationDate < $earliest || $applicationDate > $today) {
            throw ApiErrorException::translated(
                422,
                'customer_down_payment.application_date_invalid',
                'customer_down_payment.application_date_invalid',
                ['from' => $earliest, 'to' => $today],
            );
        }
    }

    private function assertWithinBalances(CustomerDownPayment $downPayment, CustomerInvoice $invoice, string $amount): void
    {
        $remaining = $downPayment->remainingAmount();
        $outstanding = $invoice->outstandingAmountDue();

        if (bccomp($amount, $remaining, 2) > 0) {
            throw ApiErrorException::translated(
                422,
                'customer_down_payment.amount_exceeds_remaining',
                'customer_down_payment.amount_exceeds_remaining',
                ['max' => $remaining],
            );
        }

        if (bccomp($amount, $outstanding, 2) > 0) {
            throw ApiErrorException::translated(
                422,
                'customer_down_payment.amount_exceeds_invoice',
                'customer_down_payment.amount_exceeds_invoice',
                ['max' => $outstanding],
            );
        }
    }

    /**
     * Bagian PPN mengikuti porsi PPN uang muka, dibatasi sisa bersih dan sisa PPN-nya. Kedua batas itu membuat pemakaian
     * yang menghabiskan uang muka mengambil tepat kedua sisanya, jadi 21320 dan PPN-nya berakhir di nol sampai sen.
     *
     * @return array{0: string, 1: string} bersih, PPN
     */
    private function splitAmount(CustomerDownPayment $downPayment, string $amount): array
    {
        $applied = $downPayment->allocations()->active();
        $remainingNet = bcsub($downPayment->amount, (string) $applied->sum('net_amount'), 2);
        $remainingTax = bcsub($downPayment->tax_amount, (string) $applied->sum('tax_amount'), 2);

        $share = BcMath::round(bcdiv(bcmul($amount, $downPayment->tax_amount, 4), $downPayment->total_amount, 10), 2);
        $taxAmount = bccomp($share, $remainingTax, 2) > 0 ? $remainingTax : $share;
        $netAmount = bcsub($amount, $taxAmount, 2);

        return bccomp($netAmount, $remainingNet, 2) > 0
            ? [$remainingNet, bcsub($amount, $remainingNet, 2)]
            : [$netAmount, $taxAmount];
    }

    /**
     * PPN yang dilepas dari uang muka mengurangi PPN keluaran faktur. Bila melebihi PPN faktur, PPN keluaran di buku
     * besar menjadi kurang saji.
     */
    private function assertWithinInvoiceVat(CustomerInvoice $invoice, string $taxAmount): void
    {
        $released = (string) $invoice->downPaymentAllocations()->active()->sum('tax_amount');
        $available = bcsub((string) $invoice->tax_amount, $released, 2);

        if (bccomp($taxAmount, '0', 2) > 0 && bccomp($taxAmount, $available, 2) > 0) {
            throw ApiErrorException::translated(
                422,
                'customer_down_payment.invoice_vat_exceeded',
                'customer_down_payment.invoice_vat_exceeded',
                ['vat' => $taxAmount, 'available' => $available],
            );
        }
    }

    private function refreshBalances(CustomerDownPayment $downPayment, CustomerInvoice $invoice): void
    {
        $applied = bcadd((string) $downPayment->allocations()->active()->sum('amount'), '0', 2);

        $downPayment->update([
            'applied_amount' => $applied,
            'status' => match (true) {
                bccomp($applied, '0', 2) === 0 => CustomerDownPayment::STATUS_CONFIRMED,
                bccomp($applied, $downPayment->total_amount, 2) >= 0 => CustomerDownPayment::STATUS_FULLY_APPLIED,
                default => CustomerDownPayment::STATUS_PARTIALLY_APPLIED,
            },
        ]);

        // Instruksi pembayaran online yang masih terbuka dibatalkan CustomerInvoice saat faktur lunas, seperti pada
        // penerimaan AR.
        $invoice->updateBalance([
            'down_payment_applied' => (string) $invoice->downPaymentAllocations()->active()->sum('amount'),
        ]);
    }
}
