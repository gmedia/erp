<?php

namespace App\Actions\BankReconciliations;

use App\Models\BankReconciliationItem;
use App\Models\BankStatementLine;
use App\Models\JournalEntryLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MatchBankReconciliationItemAction
{
    public function execute(BankReconciliationItem $item, int $journalEntryLineId): BankReconciliationItem
    {
        return DB::transaction(function () use ($item, $journalEntryLineId): BankReconciliationItem {
            $locked = BankReconciliationItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $line = JournalEntryLine::with('journalEntry')->findOrFail($journalEntryLineId);

            $this->validate($locked, $line);

            $locked->update([
                'journal_entry_line_id' => $line->id,
                'is_reconciled' => true,
            ]);

            $locked->bankReconciliation->recalculateBalances();

            return $locked->refresh();
        });
    }

    private function validate(BankReconciliationItem $item, JournalEntryLine $line): void
    {
        $reconciliation = $item->bankReconciliation;

        if ($line->account_id !== $reconciliation->account_id) {
            throw ValidationException::withMessages([
                'journal_entry_line_id' => __('bank_reconciliation.item_wrong_account'),
            ]);
        }

        if ($line->journalEntry->status !== 'posted') {
            throw ValidationException::withMessages([
                'journal_entry_line_id' => __('bank_reconciliation.journal_entry_not_posted'),
            ]);
        }

        // 1-to-1 mutual exclusivity lintas tabel: baris jurnal tidak boleh sudah dipakai item lain
        // atau baris mutasi bank (arah sebaliknya).
        $alreadyMatched = BankReconciliationItem::where('journal_entry_line_id', $line->id)
            ->where('id', '!=', $item->id)
            ->exists();

        if ($alreadyMatched) {
            throw ValidationException::withMessages([
                'journal_entry_line_id' => __('bank_reconciliation.item_match_taken'),
            ]);
        }

        $usedByStatementLine = BankStatementLine::query()
            ->where('matched_journal_entry_line_id', $line->id)
            ->exists();

        if ($usedByStatementLine) {
            throw ValidationException::withMessages([
                'journal_entry_line_id' => __('bank_reconciliation.journal_line_match_taken'),
            ]);
        }
    }
}
