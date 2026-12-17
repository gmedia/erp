<?php

namespace App\Services\DataMigration\Commit;

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\JournalEntry;
use App\Models\MigrationBatch;
use Illuminate\Database\Eloquent\Model;

/**
 * Memposting jurnal saldo awal cutover lewat {@see CreateJournalEntryAction} (T7A-PR4, #1600).
 *
 * Setiap jurnal: `journal_type = opening`, status posted, dan `branch_id` eksplisit di header serta SETIAP
 * baris, sehingga seimbang per cabang tanpa kliring antar-cabang. Jurnal tidak pernah dihapus keras;
 * pembalikan dilakukan oleh rollback lewat `ReverseDocumentJournalAction`.
 */
final class OpeningJournalPoster
{
    public const JOURNAL_TYPE = 'opening';

    public const ENTRY_NUMBER_PREFIX = 'OB-';

    public const REFERENCE_PREFIX = 'CUTOVER-OB-';

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly CutoverBatchRecorder $recorder,
    ) {}

    public static function batchReference(MigrationBatch $batch): string
    {
        return self::REFERENCE_PREFIX . $batch->ulid;
    }

    /**
     * @param  list<array{account_id: int, debit: string, credit: string, memo: string}>  $lines
     * @param  array<string, mixed>  $recordMetadata
     */
    public function post(
        MigrationBatch $batch,
        CutoverCommitContext $context,
        int $branchId,
        string $reference,
        string $description,
        array $lines,
        ?Model $source = null,
        array $recordMetadata = [],
    ): JournalEntry {
        $origin = $source ?? $batch;

        $journal = $this->createJournalEntry->execute([
            'entry_date' => $context->cutoverDate,
            'reference' => $reference,
            'description' => $description,
            'status' => 'posted',
            'journal_type' => self::JOURNAL_TYPE,
            'entry_number_prefix' => self::ENTRY_NUMBER_PREFIX,
            'branch_id' => $branchId,
            'company_id' => $context->companyId,
            'source_type' => $origin->getMorphClass(),
            'source_id' => $origin->getKey(),
            'lines' => array_map(
                static fn (array $line): array => [...$line, 'branch_id' => $branchId],
                $lines,
            ),
        ]);

        $this->recorder->record($batch, $journal, $context->userId, metadata: [
            'role' => 'opening_journal',
            'reference' => $reference,
            'branch_id' => $branchId,
            ...$recordMetadata,
        ]);

        return $journal;
    }
}
