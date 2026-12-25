<?php

namespace App\Actions\AccountingPosting;

use App\Actions\AccountingPosting\Concerns\ResolvesCustomerDownPaymentAccounts;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\CustomerDownPaymentAllocation;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Services\InterBranchClearingService;
use App\Support\Accounting\BcMath;
use App\Support\Accounting\DepartmentPostingRule;

/**
 * Jurnal pemakaian uang muka pelanggan (#2097, #2104): Dr 21320 / Dr PPN keluaran / Cr 11200, dengan penyesuaian pendapatan
 * atas selisih kurs bila nilai dasar piutang berbeda dari nilai bawaan liabilitas uang muka dan PPN-nya.
 *
 * Baris uang muka dan PPN milik cabang uang muka, baris piutang dan penyesuaian pendapatan milik cabang faktur; bila berbeda,
 * InterBranchClearingService menyeimbangkan tiap cabang lewat 1999-IBC. Nilai baris sudah dalam mata uang dasar.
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
        $adjustmentMemo = "Down Payment {$downPayment->dp_number} FX adjustment";

        $netBase = (string) ($allocation->net_base_amount ?? $allocation->net_amount);
        $taxBase = (string) ($allocation->tax_base_amount ?? $allocation->tax_amount);
        $arBase = (string) ($allocation->ar_base_amount ?? $allocation->amount);
        $revenueAdjustment = $allocation->revenue_adjustment_base !== null
            ? (string) $allocation->revenue_adjustment_base
            : bcsub($arBase, bcadd($netBase, $taxBase, 2), 2);

        if ($downPayment->branch_id !== (int) $invoice->branch_id) {
            $this->assertClearingAccountExists($entryDate);
        }

        $lines = [];

        if (bccomp($netBase, '0', 2) > 0) {
            $lines[] = [
                'account_id' => $this->downPaymentLiabilityAccount($this->resolveControlAccount, $entryDate)->id,
                'branch_id' => $downPayment->branch_id,
                'debit' => $netBase,
                'credit' => '0.00',
                'memo' => $description,
            ];
        }

        if (bccomp($taxBase, '0', 2) > 0) {
            $lines[] = [
                'account_id' => $this->downPaymentVatAccount($this->resolveControlAccount, $downPayment, $entryDate)->id,
                'branch_id' => $downPayment->branch_id,
                'debit' => $taxBase,
                'credit' => '0.00',
                'memo' => $description,
            ];
        }

        $lines[] = [
            'account_id' => $this->resolveControlAccount->execute(PostArReceiptJournalAction::AR_CONTROL_ACCOUNT_CODE, $entryDate)->id,
            'branch_id' => $invoice->branch_id,
            'debit' => '0.00',
            'credit' => $arBase,
            'memo' => $description,
        ];

        if (bccomp($revenueAdjustment, '0', 2) !== 0) {
            $lines = array_merge(
                $lines,
                $this->revenueAdjustmentLines($invoice, $entryDate, $revenueAdjustment, $adjustmentMemo),
            );
        }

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
     * Penyesuaian kurs nonmoneter (ISAK 122 / PSAK 221) mengenai baris pendapatan faktur secara proporsional. Bila faktur
     * tidak punya baris pendapatan terposting (mis. saldo awal impor), pakai akun leaf dari baris pertama faktur.
     *
     * @return list<array{account_id: int, branch_id: int, department_id: int|null, debit: string, credit: string, memo: string}>
     */
    private function revenueAdjustmentLines(
        CustomerInvoice $invoice,
        string $entryDate,
        string $adjustment,
        string $memo,
    ): array {
        $isDebit = bccomp($adjustment, '0', 2) > 0;
        $total = ltrim($adjustment, '-');
        $invoice->journalEntry?->loadMissing('lines.account');

        $revenueLines = $invoice->journalEntry === null
            ? collect()
            : $invoice->journalEntry->lines
                ->filter(fn (JournalEntryLine $line): bool => $line->account->type === 'revenue'
                    && bccomp((string) $line->credit, '0', 2) > 0)
                ->values();

        if ($revenueLines->isEmpty()) {
            $accountId = $invoice->items()->value('account_id');
            $primary = $accountId !== null ? Account::query()->find((int) $accountId) : null;
            $fallback = $primary !== null
                ? $this->resolveControlAccount->resolveLeafCounterpart($primary, $entryDate)
                : null;

            if ($fallback === null) {
                throw ApiErrorException::translated(
                    422,
                    'customer_down_payment.revenue_account_missing',
                    'customer_down_payment.revenue_account_missing',
                );
            }

            return [[
                'account_id' => $fallback->id,
                'branch_id' => (int) $invoice->branch_id,
                'department_id' => DepartmentPostingRule::resolve(
                    $invoice->department_id !== null ? (int) $invoice->department_id : null,
                    $fallback->type,
                ),
                'debit' => $isDebit ? $total : '0.00',
                'credit' => $isDebit ? '0.00' : $total,
                'memo' => $memo,
            ]];
        }

        $totalCredit = '0.00';
        $largestIndex = 0;
        foreach ($revenueLines as $index => $line) {
            $credit = (string) $line->credit;
            $totalCredit = bcadd($totalCredit, $credit, 2);
            if (bccomp($credit, (string) $revenueLines[$largestIndex]->credit, 2) > 0) {
                $largestIndex = $index;
            }
        }

        $shares = [];
        $allocated = '0.00';
        foreach ($revenueLines as $index => $line) {
            $share = $index === $largestIndex
                ? '0.00'
                : BcMath::round(bcdiv(bcmul($total, (string) $line->credit, 10), $totalCredit, 10), 2);
            $shares[$index] = $share;
            $allocated = bcadd($allocated, $share, 2);
        }

        $largestShare = bcsub($total, $allocated, 2);
        if (bccomp($largestShare, '0', 2) < 0) {
            $largestShare = $total;
            foreach ($shares as $index => $share) {
                if ($index !== $largestIndex) {
                    $shares[$index] = '0.00';
                }
            }
        }
        $shares[$largestIndex] = $largestShare;

        $result = [];
        foreach ($revenueLines as $index => $line) {
            if (bccomp($shares[$index], '0', 2) <= 0) {
                continue;
            }

            $result[] = [
                'account_id' => (int) $line->account_id,
                'branch_id' => (int) $invoice->branch_id,
                'department_id' => $line->department_id !== null ? (int) $line->department_id : null,
                'debit' => $isDebit ? $shares[$index] : '0.00',
                'credit' => $isDebit ? '0.00' : $shares[$index],
                'memo' => $memo,
            ];
        }

        return $result;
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
