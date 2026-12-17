<?php

namespace App\Services\DataMigration\Commit;

use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Models\User;
use App\Services\DataMigration\CutoverAccountResolver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Menjalankan satu potongan commit cutover (T7A-PR4, #1600) di dalam satu transaksi: potongan selesai penuh
 * atau tidak sama sekali. Baris yang sudah `committed` dilewati sehingga job aman diulang (idempoten).
 */
final class CutoverChunkRunner
{
    public function __construct(
        private readonly CutoverCommitterFactory $committers,
        private readonly CutoverAccountResolver $accounts,
    ) {}

    /**
     * @param  list<int>  $rowIds
     */
    public function run(int $companyId, int $migrationBatchId, array $rowIds, string $cutoverDate, ?int $userId): void
    {
        $this->actingAs($userId, function () use ($companyId, $migrationBatchId, $rowIds, $cutoverDate, $userId): void {
            DB::transaction(function () use ($companyId, $migrationBatchId, $rowIds, $cutoverDate, $userId): void {
                /** @var MigrationBatch $batch */
                $batch = MigrationBatch::query()->lockForUpdate()->findOrFail($migrationBatchId);

                // Batch yang sudah dikompensasi/dibatalkan tidak boleh diposting lagi oleh job sisa.
                if ($batch->status !== MigrationBatch::STATUS_COMMITTING) {
                    return;
                }

                $rows = MigrationStagingRow::query()
                    ->where('migration_batch_id', $migrationBatchId)
                    ->whereIn('id', $rowIds)
                    ->whereIn('status', [MigrationStagingRow::STATUS_PENDING, MigrationStagingRow::STATUS_VALID])
                    ->orderBy('row_number')
                    ->orderBy('id')
                    ->get();

                if ($rows->isEmpty()) {
                    return;
                }

                $context = CutoverCommitContext::make($this->accounts, $companyId, $userId, $cutoverDate);

                $this->committers->make((string) $batch->entity_type)->commit($batch, $rows, $context);
            });
        });
    }

    /**
     * Job antrean tidak membawa sesi login; pelaku commit dipasang sementara agar `created_by`/`posted_by`
     * dan audit trail menunjuk user yang memulai cutover, lalu dikembalikan.
     */
    private function actingAs(?int $userId, callable $callback): void
    {
        $user = $userId !== null ? User::query()->find($userId) : null;
        $previous = Auth::user();

        if ($user !== null) {
            Auth::setUser($user);
        }

        try {
            $callback();
        } finally {
            if ($previous !== null) {
                Auth::setUser($previous);
            } elseif ($user !== null) {
                Auth::forgetUser();
            }
        }
    }
}
