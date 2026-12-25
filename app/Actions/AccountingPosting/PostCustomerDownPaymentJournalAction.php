<?php

namespace App\Actions\AccountingPosting;

use App\Actions\AccountingPosting\Concerns\ResolvesCustomerDownPaymentAccounts;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\CustomerDownPayment;
use App\Models\JournalEntry;
use App\Services\Currency\DocumentFxCalculator;
use Illuminate\Support\Facades\DB;

/**
 * Jurnal penerimaan uang muka pelanggan (#2096): Dr kas/bank / Cr 21320 (bersih) / Cr PPN keluaran.
 *
 * Kedua sisi kredit dikonversi pada kurs komersial dokumen dan bank adalah angka penyeimbang, jadi jurnal valas seimbang
 * sampai sen. Uang muka adalah pos nonmoneter: saldo 21320 tetap pada kurs ini dan tidak ikut revaluasi kurs.
 */
class PostCustomerDownPaymentJournalAction
{
    use ResolvesCustomerDownPaymentAccounts;

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly DocumentFxCalculator $fx,
    ) {}

    public function execute(CustomerDownPayment $downPayment): ?JournalEntry
    {
        if ($downPayment->journal_entry_id !== null) {
            return $downPayment->journalEntry;
        }

        if ($downPayment->status !== CustomerDownPayment::STATUS_CONFIRMED) {
            return null;
        }

        return DB::transaction(function () use ($downPayment): JournalEntry {
            $dpDate = $downPayment->dp_date->toDateString();
            $rate = DocumentFxCalculator::validatedRateOrFail($downPayment->exchange_rate, $downPayment->currency, $dpDate);
            $netBase = $this->fx->toBaseAmount($downPayment->amount, $rate);
            $taxBase = $this->fx->toBaseAmount($downPayment->tax_amount, $rate);

            $lines = [
                $this->line($downPayment, $downPayment->bank_account_id, debit: bcadd($netBase, $taxBase, 2)),
                $this->line($downPayment, $this->downPaymentLiabilityAccount($this->resolveControlAccount, $dpDate)->id, credit: $netBase),
            ];

            if (bccomp($taxBase, '0', 2) > 0) {
                $taxAccount = $this->downPaymentVatAccount($this->resolveControlAccount, $downPayment, $dpDate);
                $lines[] = $this->line($downPayment, $taxAccount->id, credit: $taxBase);
            }

            $journalEntry = $this->createJournalEntry->execute([
                'entry_date' => $dpDate,
                'reference' => $downPayment->dp_number,
                'description' => "Customer Down Payment {$downPayment->dp_number}",
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => CustomerDownPayment::class,
                'source_id' => $downPayment->id,
                'branch_id' => $downPayment->branch_id,
                'company_id' => $downPayment->company_id,
                'lines' => $lines,
            ]);

            $downPayment->update(['journal_entry_id' => $journalEntry->id]);

            return $journalEntry;
        });
    }

    /**
     * @return array{account_id: int, debit: string, credit: string, memo: string}
     */
    private function line(CustomerDownPayment $downPayment, int $accountId, string $debit = '0.00', string $credit = '0.00'): array
    {
        return [
            'account_id' => $accountId,
            'debit' => $debit,
            'credit' => $credit,
            'memo' => "Down Payment {$downPayment->dp_number}",
        ];
    }
}
