<?php

namespace App\Actions\AccountingPosting;

use App\Actions\AccountingPosting\Concerns\ResolvesCustomerDownPaymentAccounts;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Exceptions\ApiErrorException;
use App\Models\CustomerDownPaymentAllocation;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Services\InterBranchClearingService;

/**
 * Jurnal pemakaian uang muka pelanggan (#2097): Dr 21320 (bersih) / Dr PPN keluaran / Cr 11200 (bruto).
 *
 * Baris uang muka dan PPN milik cabang uang muka, baris piutang milik cabang faktur; bila berbeda,
 * InterBranchClearingService menyeimbangkan tiap cabang lewat 1999-IBC. Hanya rupiah, jadi nilainya tidak dikonversi.
 *
 * Tidak membuka transaksi: pemanggil mengunci dokumennya dan menyimpan alokasi dalam transaksi yang sama.
 */
class PostCustomerDownPaymentAllocationJournalAction
{
    use ResolvesCustomerDownPaymentAccounts;

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly InterBranchClearingService $clearing,
    ) {}

    public function execute(CustomerDownPaymentAllocation $allocation): JournalEntry
    {
        if ($allocation->journalEntry !== null) {
            return $allocation->journalEntry;
        }

        $downPayment = $allocation->customerDownPayment;
        $invoice = $allocation->customerInvoice;
        $entryDate = $allocation->application_date->toDateString();
        $description = "Customer Down Payment {$downPayment->dp_number} applied to {$invoice->invoice_number}";

        if ($downPayment->branch_id !== (int) $invoice->branch_id) {
            $this->assertClearingAccountExists($entryDate);
        }

        $lines = [];

        if (bccomp($allocation->net_amount, '0', 2) > 0) {
            $lines[] = [
                'account_id' => $this->downPaymentLiabilityAccount($this->resolveControlAccount, $entryDate)->id,
                'branch_id' => $downPayment->branch_id,
                'debit' => $allocation->net_amount,
                'credit' => '0.00',
                'memo' => $description,
            ];
        }

        if (bccomp($allocation->tax_amount, '0', 2) > 0) {
            $lines[] = [
                'account_id' => $this->downPaymentVatAccount($this->resolveControlAccount, $downPayment, $entryDate)->id,
                'branch_id' => $downPayment->branch_id,
                'debit' => $allocation->tax_amount,
                'credit' => '0.00',
                'memo' => $description,
            ];
        }

        $lines[] = [
            'account_id' => $this->resolveControlAccount->execute(PostArReceiptJournalAction::AR_CONTROL_ACCOUNT_CODE, $entryDate)->id,
            'branch_id' => $invoice->branch_id,
            'debit' => '0.00',
            'credit' => $allocation->amount,
            'memo' => $description,
        ];

        $journalEntry = $this->createJournalEntry->execute([
            'entry_date' => $entryDate,
            'reference' => $downPayment->dp_number,
            'description' => $description,
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => CustomerDownPaymentAllocation::class,
            'source_id' => $allocation->id,
            'branch_id' => $downPayment->branch_id,
            'company_id' => $allocation->company_id,
            'lines' => $lines,
        ]);

        $allocation->update(['journal_entry_id' => $journalEntry->id]);

        return $journalEntry;
    }

    /**
     * Tanpa pemeriksaan ini, InterBranchClearingService melempar RuntimeException dan pengguna mendapat 500.
     */
    private function assertClearingAccountExists(string $entryDate): void
    {
        $fiscalYearId = FiscalYear::query()
            ->where('start_date', '<=', $entryDate)
            ->where('end_date', '>=', $entryDate)
            ->value('id');

        if ($fiscalYearId !== null && $this->clearing->resolveAccountIdForFiscalYear((int) $fiscalYearId) === null) {
            throw ApiErrorException::translated(
                422,
                'customer_down_payment.clearing_account_missing',
                'customer_down_payment.clearing_account_missing',
                ['code' => InterBranchClearingService::CLEARING_CODE, 'date' => $entryDate],
            );
        }
    }
}
