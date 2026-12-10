<?php

namespace App\Actions\BankReconciliations;

use App\Domain\Banking\ReconciliationCompanyResolver;
use App\Models\BankReconciliation;
use App\Models\BankStatementLine;
use App\Models\JournalEntryLine;
use Illuminate\Validation\ValidationException;

/**
 * Konfirmasi/override dan pelepasan match baris statement (T5B-PR9, #1301).
 *
 * Staf keuangan dapat mengonfirmasi usulan mesin (`proposed` → `matched`), mengganti
 * pasangan jurnal, atau melepas match. Validasi kandidat menjaga aturan 1-to-1:
 * baris jurnal harus posted, satu akun dengan rekening rekonsiliasi, dalam perusahaan
 * yang sama, dan belum dipakai baris statement lain.
 */
class ManageBankStatementLineMatchAction
{
    public function __construct(private readonly ReconciliationCompanyResolver $companyResolver) {}

    public function confirm(
        BankReconciliation $bankReconciliation,
        BankStatementLine $line,
        ?int $journalEntryLineId,
    ): BankStatementLine {
        $this->assertBelongsTo($bankReconciliation, $line);

        $targetId = $journalEntryLineId ?? $line->matched_journal_entry_line_id;

        if ($targetId === null) {
            throw ValidationException::withMessages([
                'journal_entry_line_id' => __('bank_reconciliation.statement_line_match_required'),
            ]);
        }

        $companyId = $this->companyResolver->resolve($bankReconciliation);
        $candidate = $this->findCandidate($bankReconciliation, $companyId, $targetId);

        if ($candidate === null) {
            throw ValidationException::withMessages([
                'journal_entry_line_id' => __('bank_reconciliation.statement_line_match_invalid'),
            ]);
        }

        $usedByOtherLine = BankStatementLine::query()
            ->where('matched_journal_entry_line_id', $targetId)
            ->whereKeyNot($line->id)
            ->exists();

        if ($usedByOtherLine) {
            throw ValidationException::withMessages([
                'journal_entry_line_id' => __('bank_reconciliation.statement_line_match_taken'),
            ]);
        }

        $line->update([
            'match_status' => BankStatementLine::MATCH_STATUS_MATCHED,
            'matched_journal_entry_line_id' => $targetId,
        ]);

        return $line->refresh();
    }

    public function unmatch(BankReconciliation $bankReconciliation, BankStatementLine $line): BankStatementLine
    {
        $this->assertBelongsTo($bankReconciliation, $line);

        $line->update([
            'match_status' => BankStatementLine::MATCH_STATUS_UNMATCHED,
            'matched_journal_entry_line_id' => null,
        ]);

        return $line->refresh();
    }

    private function assertBelongsTo(BankReconciliation $bankReconciliation, BankStatementLine $line): void
    {
        if (in_array($bankReconciliation->status, ['completed', 'cancelled'], true)) {
            throw ValidationException::withMessages([
                'status' => 'Bank reconciliation is already ' . $bankReconciliation->status . '.',
            ]);
        }

        if ($line->bank_reconciliation_id !== $bankReconciliation->id) {
            throw ValidationException::withMessages([
                'line' => __('bank_reconciliation.statement_line_not_found'),
            ]);
        }
    }

    private function findCandidate(
        BankReconciliation $bankReconciliation,
        ?int $companyId,
        int $journalEntryLineId,
    ): ?JournalEntryLine {
        return JournalEntryLine::query()
            ->whereKey($journalEntryLineId)
            ->where('account_id', $bankReconciliation->account_id)
            ->whereHas('journalEntry', function ($query) use ($companyId): void {
                $query->where('status', 'posted')
                    ->where(function ($companyQuery) use ($companyId): void {
                        if ($companyId === null) {
                            $companyQuery->whereNull('company_id');

                            return;
                        }

                        $companyQuery->where('company_id', $companyId)->orWhereNull('company_id');
                    });
            })
            ->first();
    }
}
