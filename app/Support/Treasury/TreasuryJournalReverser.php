<?php

namespace App\Support\Treasury;

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\JournalEntry;

/**
 * Jurnal balik untuk dokumen Treasury (T3B-PR2, #1049) dengan aritmetika string (BCMath murni).
 *
 * Setiap baris jurnal asli dibalik (debit <-> kredit) dan memakai nilai string apa adanya,
 * sehingga tidak ada pembulatan float. Jurnal asli tidak diubah. Periode tertutup ditolak
 * oleh CreateJournalEntryAction.
 */
final class TreasuryJournalReverser
{
    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
    ) {}

    public function reverse(
        ?int $originalJournalEntryId,
        string $reference,
        string $label,
        string $entryDate,
        int $branchId,
        string $sourceType,
        int $sourceId,
    ): ?JournalEntry {
        if ($originalJournalEntryId === null) {
            return null;
        }

        /** @var JournalEntry $original */
        $original = JournalEntry::query()->with('lines')->lockForUpdate()->findOrFail($originalJournalEntryId);

        $lines = $original->lines->map(static fn ($line): array => [
            'account_id' => $line->account_id,
            'branch_id' => $line->branch_id,
            'department_id' => $line->department_id,
            'project_id' => $line->project_id,
            'project_task_id' => $line->project_task_id,
            'debit' => (string) $line->credit,
            'credit' => (string) $line->debit,
            'memo' => 'Pembalik: ' . ($line->memo ?? $reference),
        ])->all();

        // allowGroupAccounts: pembalik baris asli ke akun kelompok selalu diterima (menyamai ReverseDocumentJournalAction, #437).
        return $this->createJournalEntry->execute([
            'entry_date' => $entryDate,
            'reference' => $reference,
            'description' => "Reversal {$label} {$reference}",
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'branch_id' => $branchId,
            'company_id' => $original->company_id,
            'lines' => $lines,
        ], false, allowGroupAccounts: true, allowClosedProjects: true);
    }
}
