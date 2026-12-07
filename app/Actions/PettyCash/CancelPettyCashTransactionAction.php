<?php

namespace App\Actions\PettyCash;

use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\FiscalYear;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * Pembatalan transaksi kas kecil yang sudah posted (T3B-PR1, #1036).
 *
 * Membuat jurnal balik lewat ReverseDocumentJournalAction, lalu mengembalikan saldo dana
 * secara atomik di bawah lockForUpdate. Pembatalan opening/replenishment yang membuat saldo
 * negatif ditolak 422. Periode tertutup ditolak oleh guard periode.
 */
class CancelPettyCashTransactionAction
{
    public function __construct(
        private readonly ReverseDocumentJournalAction $reverseJournal,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
    ) {}

    public function execute(PettyCashTransaction $transaction): PettyCashTransaction
    {
        return TransactionRetrier::run(function () use ($transaction): PettyCashTransaction {
            /** @var PettyCashFund $fund */
            $fund = PettyCashFund::query()->lockForUpdate()->findOrFail($transaction->petty_cash_fund_id);

            /** @var PettyCashTransaction $locked */
            $locked = PettyCashTransaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if ($locked->status !== PettyCashTransaction::STATUS_POSTED) {
                throw ApiErrorException::translated(422, 'treasury.not_posted', 'treasury.not_posted');
            }

            $newBalance = $this->balanceAfterReversal($locked, $fund);
            $cancelDate = Carbon::now()->format('Y-m-d');
            $this->assertPeriodOpen($cancelDate);

            $reversal = $this->reverseJournal->execute(
                document: $locked,
                reference: $locked->transaction_number,
                label: 'Kas Kecil',
                entryDate: $cancelDate,
                journalEntryId: $locked->journal_entry_id,
            );

            $fund->update(['current_balance' => $newBalance]);

            // approved_by tetap milik approver posting; pembatal dicatat lewat audit jurnal balik.
            $locked->update([
                'status' => PettyCashTransaction::STATUS_CANCELLED,
                'reversal_journal_entry_id' => $reversal?->id,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Saldo setelah pembalikan. Membalik disbursement/return menambah saldo, membalik
     * opening/replenishment menguranginya dan tidak boleh membuat saldo negatif.
     */
    private function balanceAfterReversal(PettyCashTransaction $transaction, PettyCashFund $fund): string
    {
        $balance = (string) $fund->current_balance;
        $amount = (string) $transaction->amount;

        if (in_array($transaction->type, [PettyCashTransaction::TYPE_OPENING, PettyCashTransaction::TYPE_REPLENISHMENT], true)) {
            if (bccomp($balance, $amount, 2) < 0) {
                throw ApiErrorException::translated(422, 'treasury.cancel_negative_balance', 'treasury.cancel_negative_balance');
            }

            return bcsub($balance, $amount, 2);
        }

        return bcadd($balance, $amount, 2);
    }

    private function assertPeriodOpen(string $entryDate): void
    {
        $fiscalYearId = FiscalYear::query()
            ->where('start_date', '<=', $entryDate)
            ->where('end_date', '>=', $entryDate)
            ->value('id');

        if ($fiscalYearId !== null) {
            $this->periodGuard->execute((int) $fiscalYearId, $entryDate);
        }
    }
}
