<?php

namespace App\Services\DataMigration;

use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Exceptions\ApiErrorException;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\DocumentLotAllocation;
use App\Models\JournalEntry;
use App\Models\MigrationBatch;
use App\Models\MigrationBatchRecord;
use App\Models\MigrationStagingRow;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\Unit;
use App\Services\DataMigration\Commit\CutoverBatchRecorder;
use App\Services\DataMigration\Commit\CutoverBatchRecords;
use App\Services\DataMigration\Commit\CutoverClearingBalance;
use App\Services\DataMigration\Commit\CutoverRollbackGuard;
use App\Services\DataMigration\Commit\OpeningInventoryCommitter;
use App\Services\DataMigration\Commit\OpeningJournalPoster;
use App\Services\StockPostingService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Rollback cutover dua tingkat (T7A-PR4, #1600). Jurnal terposting TIDAK PERNAH dihapus keras.
 *
 * Tier 1 ({@see CutoverRollbackGuard}): tolak 422 bila periode tertutup atau ada aktivitas hilir.
 * Tier 2: jurnal pembalik kompensasi lewat `ReverseDocumentJournalAction` (tipe `opening`, bertanggal jurnal asli,
 * sehingga TB, neraca, dan saldo kas awal kembali nol bersih), faktur/tagihan ditandai `void` (amount_due 0),
 * movement stok dibalik, aset hasil cutover dibersihkan, master dibersihkan bila tak terpakai (selain itu
 * dinonaktifkan), dan batch menjadi `rolled_back`.
 *
 * Seluruh grup dibalik atomik dalam satu transaksi, di bawah kunci perusahaan yang sama dengan commit.
 */
final class CutoverRollbackService
{
    /**
     * @var list<string>
     */
    private const ROLLBACK_ORDER = [
        MigrationPresetRegistry::ENTITY_FIXED_ASSETS,
        MigrationPresetRegistry::ENTITY_OPENING_INVENTORY,
        MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS,
        MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES,
        MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES,
        MigrationPresetRegistry::ENTITY_PRODUCTS,
        MigrationPresetRegistry::ENTITY_SUPPLIERS,
        MigrationPresetRegistry::ENTITY_CUSTOMERS,
    ];

    /**
     * Master yang dibuat batch dan dibersihkan saat rollback (hapus bila tidak terpakai, selain itu nonaktif).
     *
     * @var list<class-string<Model>>
     */
    private const CLEANABLE_RECORDS = [
        Customer::class,
        Supplier::class,
        Product::class,
        ProductCategory::class,
        Unit::class,
        AssetCategory::class,
    ];

    public function __construct(
        private readonly CutoverRollbackGuard $guard,
        private readonly ReverseDocumentJournalAction $reverseJournal,
        private readonly StockPostingService $stock,
        private readonly CutoverBatchRecorder $recorder,
        private readonly CutoverClearingBalance $clearing,
    ) {}

    /**
     * Rollback batch `committed` (satu batch atau satu grup). Tier 1 dijalankan untuk seluruh batch sebelum
     * Tier 2 menulis apa pun.
     *
     * @param  list<MigrationBatch>  $batches
     * @return array{
     *     batches: list<MigrationBatch>,
     *     reversal_journal_ids: list<int>,
     *     clearing_39900_net_by_branch: array<int, string>,
     * }
     */
    public function rollback(int $companyId, ?int $userId, array $batches): array
    {
        $lock = Cache::lock(CutoverCommitService::lockName($companyId), 900);

        if (! $lock->get()) {
            throw ApiErrorException::translated(
                409,
                'data_migration.cutover_in_progress',
                'data_migration.cutover_in_progress',
            );
        }

        try {
            $locked = DB::transaction(function () use ($batches, $userId): array {
                $fresh = $this->lockCommitted($batches);

                // Tier 1: pra-pemeriksaan tanpa efek samping; Tier 2 hanya jalan bila seluruhnya lolos.
                $this->guard->assertRollbackable($fresh);

                return $this->reverse($fresh, $userId, null);
            });
        } finally {
            $lock->release();
        }

        return [
            'batches' => $locked['batches'],
            'reversal_journal_ids' => $locked['reversal_journal_ids'],
            'clearing_39900_net_by_branch' => $this->clearing->netByBranch($companyId),
        ];
    }

    /**
     * Kompensasi commit gagal: tanpa Tier 1 (rekaman baru saja dibuat di bawah kunci yang sama) dan batch
     * berakhir `failed`, bukan `rolled_back`.
     *
     * @param  list<MigrationBatch>  $batches
     * @param  array<string, mixed>  $failure
     */
    public function compensateFailedCommit(int $companyId, array $batches, ?int $userId, array $failure): void
    {
        DB::transaction(function () use ($batches, $userId, $failure): void {
            $this->reverse($this->orderForRollback($batches), $userId, $failure);
        });
    }

    /**
     * @param  list<MigrationBatch>  $batches
     * @return list<MigrationBatch>
     */
    private function lockCommitted(array $batches): array
    {
        $locked = MigrationBatch::query()
            ->whereIn('id', array_map(static fn (MigrationBatch $batch): int => (int) $batch->id, $batches))
            ->lockForUpdate()
            ->get();

        foreach ($locked as $batch) {
            if ($batch->status !== MigrationBatch::STATUS_COMMITTED) {
                throw ApiErrorException::translated(
                    422,
                    'data_migration.rollback_not_committed',
                    'data_migration.rollback_not_committed',
                    ['status' => (string) $batch->status],
                );
            }
        }

        return $this->orderForRollback($locked->all());
    }

    /**
     * @param  list<MigrationBatch>  $batches
     * @return list<MigrationBatch>
     */
    private function orderForRollback(array $batches): array
    {
        $position = static function (MigrationBatch $batch): int {
            $index = array_search((string) $batch->entity_type, self::ROLLBACK_ORDER, true);

            return $index === false ? count(self::ROLLBACK_ORDER) : $index;
        };

        usort(
            $batches,
            static fn (MigrationBatch $a, MigrationBatch $b): int => [$position($a), -$a->id]
                <=> [$position($b), -$b->id],
        );

        return $batches;
    }

    /**
     * Tier 2.
     *
     * @param  list<MigrationBatch>  $batches
     * @param  array<string, mixed>|null  $failure  null = rollback biasa; terisi = kompensasi commit gagal
     * @return array{batches: list<MigrationBatch>, reversal_journal_ids: list<int>}
     */
    private function reverse(array $batches, ?int $userId, ?array $failure): array
    {
        $reversalIds = [];

        foreach ($batches as $batch) {
            $records = CutoverBatchRecords::forBatch($batch);

            $this->voidDocuments($records);
            $reversalIds = [...$reversalIds, ...$this->reverseJournals($batch, $records, $userId)];
            $this->reverseStock($batch, $records, $userId);
            $this->removeAssets($records);
            $this->cleanMasters($batch, $records, $userId);
            $this->finish($batch, $failure);
        }

        return [
            'batches' => array_map(static fn (MigrationBatch $batch): MigrationBatch => $batch->refresh(), $batches),
            'reversal_journal_ids' => $reversalIds,
        ];
    }

    private function voidDocuments(CutoverBatchRecords $records): void
    {
        foreach ([CustomerInvoice::class, SupplierBill::class] as $class) {
            foreach ($records->createdIds($class, newestFirst: true) as $id) {
                $document = $class::query()->lockForUpdate()->find($id);

                if ($document !== null && ! in_array($document->status, ['void', 'cancelled'], true)) {
                    // Hook `saving` model memaksa amount_due = 0 untuk status void.
                    $document->forceFill(['status' => 'void'])->save();
                }
            }
        }
    }

    /**
     * @return list<int> id jurnal pembalik
     */
    private function reverseJournals(MigrationBatch $batch, CutoverBatchRecords $records, ?int $userId): array
    {
        $reversalIds = [];
        $alreadyReversed = $records->reversedJournalIds();

        foreach ($records->createdIds(JournalEntry::class, newestFirst: true) as $journalId) {
            if (in_array($journalId, $alreadyReversed, true)) {
                continue;
            }

            $original = JournalEntry::query()->find($journalId);

            if ($original === null) {
                continue;
            }

            $reversal = $this->reverseJournal->execute(
                $original->source ?? $batch,
                (string) ($original->reference ?? OpeningJournalPoster::batchReference($batch)),
                __('data_migration.commit.reversal_label'),
                $original->entry_date->toDateString(),
                OpeningJournalPoster::JOURNAL_TYPE,
                (int) $original->id,
            );

            if ($reversal !== null) {
                $reversalIds[] = (int) $reversal->id;
                $this->recorder->record($batch, $reversal, $userId, metadata: [
                    'role' => 'reversal_journal',
                    'reverses_journal_entry_id' => (int) $original->id,
                    'reference' => $reversal->reference,
                ]);
            }
        }

        return $reversalIds;
    }

    private function reverseStock(MigrationBatch $batch, CutoverBatchRecords $records, ?int $userId): void
    {
        if ($records->createdIds(StockMovement::class) === []) {
            return;
        }

        // Pembalik bertanggal movement asli (tanggal cutover) agar kartu stok kembali nol pada tanggal yang sama.
        $this->stock->reverseDocument(
            $batch->getMorphClass(),
            (int) $batch->id,
            'adjustment',
            $userId,
            StockPostingService::TRIGGER_EDIT,
        );

        DocumentLotAllocation::query()
            ->where('document_item_type', OpeningInventoryCommitter::LOT_DOCUMENT_TYPE)
            ->whereIn(
                'document_item_id',
                MigrationStagingRow::query()->where('migration_batch_id', $batch->id)->select('id'),
            )
            ->delete();
    }

    private function removeAssets(CutoverBatchRecords $records): void
    {
        foreach ($records->createdIds(Asset::class, newestFirst: true) as $assetId) {
            // Tier 1 menjamin aset belum punya penyusutan/mutasi; baris aset hasil cutover dibersihkan bersih.
            Asset::query()->withTrashed()->whereKey($assetId)->first()?->forceDelete();
        }
    }

    private function cleanMasters(MigrationBatch $batch, CutoverBatchRecords $records, ?int $userId): void
    {
        foreach (self::CLEANABLE_RECORDS as $class) {
            foreach ($records->createdIds($class, newestFirst: true) as $id) {
                $model = $class::query()->find($id);

                if ($model === null) {
                    continue;
                }

                try {
                    DB::transaction(static fn () => $model->delete());
                    $this->recorder->record(
                        $batch,
                        $model,
                        $userId,
                        MigrationBatchRecord::ACTION_DELETED,
                        ['reason' => 'rollback'],
                    );
                } catch (QueryException $e) {
                    if (! $this->isForeignKeyViolation($e)) {
                        throw $e;
                    }

                    // Masih dirujuk dokumen (mis. faktur void hasil cutover yang sama): nonaktifkan, jangan hapus.
                    if ($model->offsetExists('status')) {
                        $model->forceFill(['status' => 'inactive'])->save();
                    }

                    $this->recorder->record(
                        $batch,
                        $model,
                        $userId,
                        MigrationBatchRecord::ACTION_UPDATED,
                        ['reason' => 'rollback_deactivated'],
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $failure
     */
    private function finish(MigrationBatch $batch, ?array $failure): void
    {
        MigrationStagingRow::query()
            ->where('migration_batch_id', $batch->id)
            ->where('status', MigrationStagingRow::STATUS_COMMITTED)
            ->update(['status' => MigrationStagingRow::STATUS_ROLLED_BACK, 'committed_at' => null]);

        $metadata = is_array($batch->metadata) ? $batch->metadata : [];

        if ($failure !== null) {
            $batch->forceFill([
                'status' => MigrationBatch::STATUS_FAILED,
                'metadata' => [...$metadata, 'commit_failure' => [...$failure, 'compensated' => true]],
            ])->save();

            return;
        }

        $batch->forceFill([
            'status' => MigrationBatch::STATUS_ROLLED_BACK,
            'rolled_back_at' => now(),
            'metadata' => [...$metadata, 'rollback' => ['at' => now()->toIso8601String()]],
        ])->save();
    }

    private function isForeignKeyViolation(QueryException $e): bool
    {
        return (string) $e->getCode() === '23000' && (int) ($e->errorInfo[1] ?? 0) === 1451;
    }
}
