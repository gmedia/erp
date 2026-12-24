<?php

namespace App\Actions\JournalEntries;

use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Exceptions\ApiErrorException;
use App\Models\JournalEntry;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Membalik jurnal manual yang sudah diposting (#2048).
 *
 * Jurnal asal tidak diubah dan tetap `posted`. Tautannya ada di jurnal pembalik: `source_type`/`source_id` menunjuk ke
 * jurnal asal (lihat JournalEntry::reversal()). Jurnal asal dikunci lebih dulu, jadi klik ganda hanya menghasilkan satu
 * pembalik.
 */
class ReverseJournalEntryAction
{
    public function __construct(
        private readonly ReverseDocumentJournalAction $reverseDocumentJournal,
    ) {}

    /**
     * @param  string|null  $reversalDate  Y-m-d; null = hari ini, atau tanggal jurnal asal bila jurnal itu bertanggal nanti.
     */
    public function execute(JournalEntry $journalEntry, ?string $reversalDate = null, ?string $reason = null): JournalEntry
    {
        return TransactionRetrier::run(function () use ($journalEntry, $reversalDate, $reason): JournalEntry {
            $original = JournalEntry::query()
                ->whereKey($journalEntry->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertReversible($original);

            $originalDate = $original->entry_date->toDateString();
            $entryDate = $reversalDate ?? max(now()->toDateString(), $originalDate);

            if ($entryDate < $originalDate) {
                throw ValidationException::withMessages([
                    'reversal_date' => __('validation.journal_entry_reversal.date_before_entry'),
                ]);
            }

            $reversal = $this->post($original, $entryDate, $reason);

            activity('finance')
                ->performedOn($original)
                ->causedBy(Auth::user())
                ->event('reversed')
                ->withProperties([
                    'reversal_journal_entry_id' => $reversal->id,
                    'reversal_entry_number' => $reversal->entry_number,
                    'reversal_date' => $entryDate,
                    'reason' => $reason,
                ])
                ->log('reversed');

            return $reversal;
        });
    }

    private function assertReversible(JournalEntry $original): void
    {
        if ($original->status !== 'posted') {
            throw ApiErrorException::translated(422, 'journal_entry.not_posted', 'journal_entry.not_posted');
        }

        if ($original->isReversal()) {
            throw ApiErrorException::translated(
                422,
                'journal_entry.reversal_not_reversible',
                'journal_entry.reversal_not_reversible',
            );
        }

        if (! $original->isManual()) {
            throw ApiErrorException::translated(422, 'journal_entry.not_manual', 'journal_entry.not_manual');
        }

        if ($original->reversal !== null) {
            throw ApiErrorException::translated(
                422,
                'journal_entry.already_reversed',
                'journal_entry.already_reversed',
                ['number' => $original->reversal->entry_number],
            );
        }
    }

    private function post(JournalEntry $original, string $entryDate, ?string $reason): JournalEntry
    {
        $description = __('accounting_posting.reversal_description', ['description' => $original->entry_number]);

        try {
            return $this->reverseDocumentJournal->execute(
                document: $original,
                reference: $original->entry_number,
                label: $original->entry_number,
                entryDate: $entryDate,
                journalType: $original->journal_type,
                journalEntryId: $original->id,
                description: $reason === null ? $description : "{$description}: {$reason}",
                keepLineMemos: true,
            ) ?? throw new LogicException("Journal entry {$original->id} was not reversed.");
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            // Tahun fiskal atau periode tertutup dilaporkan di `entry_date`; field di form ini bernama `reversal_date`.
            throw isset($errors['entry_date'])
                ? ValidationException::withMessages(['reversal_date' => $errors['entry_date']])
                : $exception;
        }
    }
}
