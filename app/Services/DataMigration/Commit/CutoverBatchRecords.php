<?php

namespace App\Services\DataMigration\Commit;

use App\Models\JournalEntry;
use App\Models\MigrationBatch;
use App\Models\MigrationBatchRecord;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Pembaca jejak `migration_batch_records` satu batch (T7A-PR4, #1600) untuk rollback dua tingkat.
 *
 * Hanya record `created` asli yang dihitung; penanda jurnal pembalik (`role = reversal_journal`) dan catatan
 * pembersihan tidak ikut sebagai record yang harus dibalik.
 */
final class CutoverBatchRecords
{
    public const ROLE_REVERSAL_JOURNAL = 'reversal_journal';

    /**
     * @param  Collection<int, MigrationBatchRecord>  $records  urut id naik
     */
    private function __construct(private readonly Collection $records) {}

    public static function forBatch(MigrationBatch $batch): self
    {
        return new self(
            MigrationBatchRecord::query()
                ->where('migration_batch_id', $batch->id)
                ->orderBy('id')
                ->get(),
        );
    }

    /**
     * Id record asli bertipe $type yang dibuat batch.
     *
     * @param  class-string<Model>  $type
     * @return list<int>
     */
    public function createdIds(string $type, bool $newestFirst = false): array
    {
        $morphClass = (new $type)->getMorphClass();
        $ids = $this->records
            ->filter(static fn (MigrationBatchRecord $record): bool => $record->record_type === $morphClass
                && $record->action === MigrationBatchRecord::ACTION_CREATED
                && ($record->metadata['role'] ?? null) !== self::ROLE_REVERSAL_JOURNAL)
            ->pluck('record_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        return $newestFirst ? array_reverse($ids) : $ids;
    }

    /**
     * Id jurnal asli yang sudah memiliki jurnal pembalik tercatat.
     *
     * @return list<int>
     */
    public function reversedJournalIds(): array
    {
        $journalMorphClass = (new JournalEntry)->getMorphClass();

        return $this->records
            ->filter(static fn (MigrationBatchRecord $record): bool => $record->record_type === $journalMorphClass
                && ($record->metadata['role'] ?? null) === self::ROLE_REVERSAL_JOURNAL)
            ->map(static fn (MigrationBatchRecord $record): int => (int) (
                $record->metadata['reverses_journal_entry_id'] ?? 0
            ))
            ->filter()
            ->values()
            ->all();
    }
}
