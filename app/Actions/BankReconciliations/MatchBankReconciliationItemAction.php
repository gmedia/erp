<?php

namespace App\Actions\BankReconciliations;

use App\Domain\Banking\ReconciliationCompanyResolver;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\BankStatementLine;
use App\Models\JournalEntryLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MatchBankReconciliationItemAction
{
    public function __construct(
        private readonly ReconciliationCompanyResolver $companyResolver,
        private readonly CompanyScopeResolver $companies,
    ) {}

    public function execute(BankReconciliationItem $item, int $journalEntryLineId): BankReconciliationItem
    {
        return DB::transaction(function () use ($item, $journalEntryLineId): BankReconciliationItem {
            // Serialisasi mutasi match per rekonsiliasi: lock rekonsiliasi lebih dulu, lalu item,
            // lalu baris jurnal target (urutan id) sebelum cek exists() lintas tabel.
            $reconciliation = BankReconciliation::query()
                ->whereKey($item->bank_reconciliation_id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked = BankReconciliationItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            $line = JournalEntryLine::query()
                ->with('journalEntry')
                ->whereKey($journalEntryLineId)
                ->orderBy('id')
                ->lockForUpdate()
                ->firstOrFail();

            $this->validate($reconciliation, $locked, $line);

            $locked->update([
                'journal_entry_line_id' => $line->id,
                'is_reconciled' => true,
            ]);

            $reconciliation->recalculateBalances();

            return $locked->refresh();
        });
    }

    private function validate(
        BankReconciliation $reconciliation,
        BankReconciliationItem $item,
        JournalEntryLine $line,
    ): void {
        if (in_array($reconciliation->status, ['completed', 'cancelled'], true)) {
            throw ApiErrorException::translated(
                422,
                'bank_reconciliation.already_final',
                'bank_reconciliation.already_final',
                ['status' => $reconciliation->status],
            );
        }

        if ($line->account_id !== $reconciliation->account_id) {
            throw ValidationException::withMessages([
                'journal_entry_line_id' => __('bank_reconciliation.item_wrong_account'),
            ]);
        }

        // Cegah kebocoran GL lintas perusahaan: jurnal target harus milik perusahaan rekonsiliasi.
        // Baris legacy tanpa company_id hanya boleh dipakai perusahaan default.
        $companyId = $this->companyResolver->resolve($reconciliation);
        $lineCompanyId = $line->journalEntry?->company_id !== null
            ? (int) $line->journalEntry->company_id
            : null;

        $companyMatches = $companyId === null
            ? $lineCompanyId === null
            : ($lineCompanyId === $companyId
                || ($lineCompanyId === null && $companyId === $this->companies->defaultCompanyId()));

        if (! $companyMatches) {
            throw ApiErrorException::translated(
                422,
                'bank_reconciliation.company_mismatch',
                'bank_reconciliation.company_mismatch',
            );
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
