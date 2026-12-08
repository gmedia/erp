<?php

namespace App\Actions\Intercompany;

use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\IntercompanyTransaction;
use App\Support\Database\TransactionRetrier;
use App\Support\Intercompany\IntercompanyPeriodGuard;
use Illuminate\Support\Facades\Auth;

/**
 * Pembalikan atomik transaksi antar perusahaan (T4D-PR4, #1093): hanya dari `posted`, tanggal
 * pembalik >= tanggal transaksi, periode KEDUA perusahaan terbuka pada tanggal pembalik. Kedua
 * jurnal dibalik dalam satu transaksi; kegagalan di salah satu membatalkan semuanya.
 */
class ReverseIntercompanyTransactionAction
{
    public function __construct(
        private readonly ReverseDocumentJournalAction $reverseJournal,
        private readonly AssertPeriodOpenForPostingAction $periodGuard,
    ) {}

    public function execute(IntercompanyTransaction $transaction, string $reversalDate, string $reason): IntercompanyTransaction
    {
        return TransactionRetrier::run(function () use ($transaction, $reversalDate, $reason): IntercompanyTransaction {
            /** @var IntercompanyTransaction $locked */
            $locked = IntercompanyTransaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if ($locked->status !== IntercompanyTransaction::STATUS_POSTED) {
                throw ApiErrorException::translated(422, 'intercompany.not_posted', 'intercompany.not_posted');
            }

            if ($reversalDate < $locked->transaction_date->toDateString()) {
                throw ApiErrorException::translated(422, 'intercompany.reversal_date_before_transaction', 'intercompany.reversal_date_before_transaction');
            }

            if ($locked->source_journal_entry_id === null || $locked->target_journal_entry_id === null) {
                throw ApiErrorException::translated(422, 'intercompany.not_posted', 'intercompany.not_posted');
            }

            IntercompanyPeriodGuard::assertBothOpen($this->periodGuard, $locked, $reversalDate);

            $source = $this->reverseJournal->execute(
                $locked,
                $locked->transaction_number,
                'antar perusahaan (sumber)',
                $reversalDate,
                journalEntryId: (int) $locked->source_journal_entry_id,
            );
            $target = $this->reverseJournal->execute(
                $locked,
                $locked->transaction_number,
                'antar perusahaan (target)',
                $reversalDate,
                journalEntryId: (int) $locked->target_journal_entry_id,
            );

            if ($source === null || $target === null) {
                throw ApiErrorException::translated(422, 'intercompany.not_posted', 'intercompany.not_posted');
            }

            $locked->update([
                'status' => IntercompanyTransaction::STATUS_REVERSED,
                'source_reversal_journal_entry_id' => $source->id,
                'target_reversal_journal_entry_id' => $target->id,
                'reversed_by' => Auth::id(),
                'reversed_at' => now(),
                'reversal_reason' => $reason,
            ]);

            return $locked->refresh()->load(IntercompanyTransaction::RESOURCE_RELATIONS);
        }, 'concurrency.conflict');
    }
}
