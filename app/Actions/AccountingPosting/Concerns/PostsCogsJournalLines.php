<?php

namespace App\Actions\AccountingPosting\Concerns;

use App\Models\JournalEntry;

/**
 * Pembentukan dan posting dua baris HPP/persediaan bersama (T1B-PR8).
 *
 * Dipakai bersama PostDeliveryOrderCogsJournalAction (pengiriman: Dr HPP / Cr Persediaan) dan
 * PostSalesReturnCogsJournalAction (retur: Dr Persediaan / Cr HPP). Arah baris ditentukan pemanggil,
 * sehingga logika baris, cabang, dan CreateJournalEntry tidak diduplikasi (SonarCloud).
 *
 * Pemakai WAJIB menyediakan properti `$createJournalEntry` (CreateJournalEntryAction).
 */
trait PostsCogsJournalLines
{
    private function postCogsJournal(
        string $entryDate,
        string $reference,
        string $description,
        string $memo,
        int $headerBranchId,
        int $debitAccountId,
        int $debitBranchId,
        int $creditAccountId,
        int $creditBranchId,
        float $amount,
        string $sourceType,
        int $sourceId,
    ): JournalEntry {
        return $this->createJournalEntry->execute([
            'entry_date' => $entryDate,
            'reference' => $reference,
            'description' => $description,
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'branch_id' => $headerBranchId,
            'lines' => [
                [
                    'account_id' => $debitAccountId,
                    'branch_id' => $debitBranchId,
                    'debit' => $amount,
                    'credit' => 0,
                    'memo' => $memo,
                ],
                [
                    'account_id' => $creditAccountId,
                    'branch_id' => $creditBranchId,
                    'debit' => 0,
                    'credit' => $amount,
                    'memo' => $memo,
                ],
            ],
        ]);
    }
}
