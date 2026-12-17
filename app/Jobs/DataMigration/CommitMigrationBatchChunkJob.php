<?php

namespace App\Jobs\DataMigration;

use App\Services\DataMigration\Commit\CutoverChunkRunner;
use DateTimeInterface;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Satu potongan (maks. 500 baris staging) commit cutover (T7A-PR4, #1600) di dalam `Bus::batch()`.
 *
 * - `WithoutOverlapping("cutover:{companyId}")`: tidak pernah ada dua potongan cutover satu perusahaan yang
 *   berjalan bersamaan (selain kunci `Cache::lock` yang menjaga gerbang + antrean di CutoverCommitService).
 * - `maxExceptions = 1`: satu kegagalan memposting final, tidak diulang buta; kegagalan membatalkan batch dan
 *   memicu kompensasi (pembalikan jurnal yang sudah terposting) lewat callback `catch` batch.
 * - Hanya membawa id/skalar (tanpa model) agar aman diserialisasi.
 */
final class CommitMigrationBatchChunkJob implements ShouldQueue
{
    use Batchable, InteractsWithQueue, Queueable;

    public int $tries = 0;

    public int $maxExceptions = 1;

    public int $timeout = 900;

    /**
     * @param  list<int>  $rowIds
     */
    public function __construct(
        public readonly int $companyId,
        public readonly int $migrationBatchId,
        public readonly array $rowIds,
        public readonly string $cutoverDate,
        public readonly ?int $userId,
    ) {}

    public static function overlapKey(int $companyId): string
    {
        return 'cutover:' . $companyId;
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping(self::overlapKey($this->companyId)))->releaseAfter(10)->expireAfter(1800)];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(2);
    }

    public function handle(CutoverChunkRunner $runner): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $runner->run($this->companyId, $this->migrationBatchId, $this->rowIds, $this->cutoverDate, $this->userId);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Cutover commit chunk failed', [
            'company_id' => $this->companyId,
            'migration_batch_id' => $this->migrationBatchId,
            'rows' => count($this->rowIds),
            'error' => $exception->getMessage(),
        ]);
    }
}
