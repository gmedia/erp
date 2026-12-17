<?php

namespace App\Services\DataMigration;

use App\Exceptions\ApiErrorException;
use App\Exceptions\CutoverRejectedException;
use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Services\DataMigration\Commit\CutoverClearingBalance;
use App\Services\DataMigration\Commit\CutoverCommitPlanner;
use App\Services\DataMigration\Commit\CutoverCommitPreflight;
use Closure;
use Illuminate\Bus\Batch;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Mesin commit cutover `Bus::batch()` (T7A-PR4, #1600).
 *
 * Alur: kunci perusahaan `Cache::lock("cutover:{companyId}")` -> ulangi dry-run DI DALAM kunci -> gerbang
 * (`commit_ready`, tanpa baris error, periode terbuka, Dr = Cr, 39900 = 0.00 per cabang) -> pra-pemeriksaan
 * tabrakan nomor -> status `committing` -> `Bus::batch()` potongan 500 baris -> setelah seluruh potongan
 * selesai, verifikasi 39900 = 0.00 per cabang pada jurnal terposting lalu tandai `committed`.
 *
 * Kunci dipegang sampai batch selesai (dilepas di callback `finally`), jadi satu perusahaan tidak pernah
 * menjalankan dua commit/rollback cutover bersamaan. Kegagalan satu potongan membatalkan batch dan memicu
 * kompensasi (jurnal yang sudah terposting dibalik) sehingga buku tetap konsisten.
 */
final class CutoverCommitService
{
    public const LOCK_SECONDS = 7200;

    /**
     * @var list<string>
     */
    public const MASTER_ENTITY_TYPES = [
        MigrationPresetRegistry::ENTITY_CUSTOMERS,
        MigrationPresetRegistry::ENTITY_SUPPLIERS,
        MigrationPresetRegistry::ENTITY_PRODUCTS,
    ];

    public function __construct(
        private readonly CutoverDryRunReconciliationService $dryRun,
        private readonly CutoverCommitPlanner $planner,
        private readonly CutoverCommitPreflight $preflight,
        private readonly CutoverClearingBalance $clearing,
        private readonly CutoverRollbackService $rollback,
    ) {}

    public static function lockName(int $companyId): string
    {
        return 'cutover:' . $companyId;
    }

    /**
     * Commit cutover finansial (atau campuran) untuk daftar batch atau semua batch ber-tanggal cutover tertentu.
     *
     * @param  list<string>|null  $batchUlids
     * @return array{
     *     group_ulid: string,
     *     job_batch_id: string|null,
     *     cutover_date: string,
     *     completed: bool,
     *     batches: list<MigrationBatch>,
     *     clearing_39900_summary: list<array<string, mixed>>,
     * }
     */
    public function commitGroup(int $companyId, ?int $userId, ?array $batchUlids, ?string $cutoverDate): array
    {
        return $this->run($companyId, $userId, function () use ($companyId, $batchUlids, $cutoverDate): array {
            if ($batchUlids !== null && $batchUlids !== []) {
                $this->assertCommittableByUlid($companyId, $batchUlids);
            }

            return $this->dryRun->reconcile($companyId, $batchUlids, $cutoverDate);
        });
    }

    /**
     * Commit satu batch master (`customers`/`suppliers`/`products`). Batch finansial wajib lewat commit grup
     * agar gerbang 39900 menilai seluruh set (GL + subledger) sekaligus.
     *
     * @return array{
     *     group_ulid: string,
     *     job_batch_id: string|null,
     *     cutover_date: string,
     *     completed: bool,
     *     batches: list<MigrationBatch>,
     *     clearing_39900_summary: list<array<string, mixed>>,
     * }
     */
    public function commitMasterBatch(int $companyId, ?int $userId, MigrationBatch $batch): array
    {
        if (! in_array((string) $batch->entity_type, self::MASTER_ENTITY_TYPES, true)) {
            throw ApiErrorException::translated(
                422,
                'data_migration.commit_requires_group',
                'data_migration.commit_requires_group',
            );
        }

        return $this->run($companyId, $userId, function () use ($batch): array {
            $this->assertCommittable($batch);

            return $this->dryRun->dryRunBatch($batch);
        });
    }

    /**
     * Dipanggil callback `then` setelah seluruh potongan sukses: verifikasi pasca-commit 39900 = 0.00 per
     * cabang, pastikan tidak ada baris tersisa, lalu tandai batch `committed`. Pelanggaran memicu kompensasi.
     * Tidak pernah melempar (pengecualian di callback batch hanya dilaporkan, bukan menggagalkan job).
     *
     * @param  list<int>  $batchIds
     */
    public function finalize(int $companyId, array $batchIds, string $groupUlid, string $jobBatchId, ?int $userId): void
    {
        try {
            $batches = MigrationBatch::query()
                ->whereIn('id', $batchIds)
                ->where('status', MigrationBatch::STATUS_COMMITTING)
                ->orderBy('id')
                ->get();

            if ($batches->isEmpty()) {
                return;
            }

            $this->assertAllRowsCommitted($batches->all());
            $net = $this->clearing->netByBranch($companyId, $batches);

            if (! $this->clearing->allZero($net)) {
                throw new CutoverRejectedException(
                    'data_migration.commit_clearing_nonzero',
                    __('data_migration.commit.clearing_nonzero'),
                    ['clearing_39900_net_by_branch' => $net],
                );
            }

            DB::transaction(function () use ($batches, $groupUlid, $jobBatchId, $net): void {
                foreach ($batches as $batch) {
                    $metadata = is_array($batch->metadata) ? $batch->metadata : [];
                    $commit = is_array($metadata['commit'] ?? null) ? $metadata['commit'] : [];

                    $batch->forceFill([
                        'status' => MigrationBatch::STATUS_COMMITTED,
                        'committed_at' => now(),
                        'metadata' => [
                            ...$metadata,
                            'commit' => [
                                ...$commit,
                                'group_ulid' => $groupUlid,
                                'job_batch_id' => $jobBatchId,
                                'completed_at' => now()->toIso8601String(),
                                'clearing_39900_net_by_branch' => $net,
                            ],
                        ],
                    ])->save();
                }
            });
        } catch (Throwable $e) {
            report($e);
            $this->compensate($companyId, $batchIds, $userId, $e);
        }
    }

    /**
     * Kompensasi commit gagal: balik apa pun yang sempat terposting, lalu tandai batch `failed`.
     * Idempoten — hanya batch yang masih `committing` yang disentuh.
     *
     * @param  list<int>  $batchIds
     */
    public function compensate(int $companyId, array $batchIds, ?int $userId, Throwable $cause): void
    {
        $batches = MigrationBatch::query()
            ->whereIn('id', $batchIds)
            ->where('status', MigrationBatch::STATUS_COMMITTING)
            ->orderBy('id')
            ->get();

        if ($batches->isEmpty()) {
            return;
        }

        $failure = [
            'message' => Str::limit($cause->getMessage(), 500),
            'type' => $cause::class,
            'at' => now()->toIso8601String(),
        ];

        try {
            $this->rollback->compensateFailedCommit($companyId, $batches->all(), $userId, $failure);
        } catch (Throwable $compensationFailure) {
            report($compensationFailure);
            Log::critical('Cutover compensation failed; manual reversal required', [
                'company_id' => $companyId,
                'migration_batch_ids' => $batchIds,
                'error' => $compensationFailure->getMessage(),
            ]);
        }
    }

    /**
     * @param  Closure(): array<string, mixed>  $reconcile  menjalankan ulang dry-run DI DALAM kunci
     * @return array{
     *     group_ulid: string,
     *     job_batch_id: string|null,
     *     cutover_date: string,
     *     completed: bool,
     *     batches: list<MigrationBatch>,
     *     clearing_39900_summary: list<array<string, mixed>>,
     * }
     */
    private function run(int $companyId, ?int $userId, Closure $reconcile): array
    {
        $lock = Cache::lock(self::lockName($companyId), self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw ApiErrorException::translated(
                409,
                'data_migration.cutover_in_progress',
                'data_migration.cutover_in_progress',
            );
        }

        try {
            $report = $reconcile();
            $this->assertCommitReady($report);

            $batches = $this->loadBatches($report);
            $this->preflight->assertNoCollisions($batches);

            $dispatched = $this->dispatchBatch($companyId, $userId, $lock, $report, $batches);
        } catch (Throwable $e) {
            // Gerbang menolak / dispatch sinkron gagal: seluruh proses berakhir, kunci harus dilepas.
            $lock->release();

            throw $e;
        }

        // Setelah dispatch berhasil, kunci dimiliki batch antrean dan dilepas callback `finally`; kegagalan
        // menyusun ringkasan di sini tidak boleh membebaskan kunci yang masih melindungi job yang berjalan.
        return $this->summarize($dispatched, $report);
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  list<MigrationBatch>  $batches
     * @return array{group_ulid: string, job_batch_id: string, cutover_date: string, batch_ids: list<int>}
     */
    private function dispatchBatch(int $companyId, ?int $userId, Lock $lock, array $report, array $batches): array
    {
        $cutoverDate = (string) $report['cutover_date'];
        $jobs = $this->planner->plan($companyId, $userId, $cutoverDate, $batches);

        if ($jobs === []) {
            throw ApiErrorException::translated(
                422,
                'data_migration.commit_nothing_to_commit',
                'data_migration.commit_nothing_to_commit',
            );
        }

        $groupUlid = (string) Str::ulid();
        $batchIds = array_map(static fn (MigrationBatch $batch): int => (int) $batch->id, $batches);
        $batchUlids = array_map(static fn (MigrationBatch $batch): string => (string) $batch->ulid, $batches);
        $owner = $lock->owner();
        $lockName = self::lockName($companyId);

        $this->markCommitting($batches, $groupUlid, $batchUlids, $cutoverDate, $userId);

        try {
            $jobBatch = Bus::batch($jobs)
                ->name('cutover-commit:' . $groupUlid)
                ->then(static function (Batch $jobBatch) use ($companyId, $batchIds, $groupUlid, $userId): void {
                    app(CutoverCommitService::class)->finalize(
                        $companyId,
                        $batchIds,
                        $groupUlid,
                        $jobBatch->id,
                        $userId,
                    );
                })
                ->catch(static function (Batch $jobBatch, Throwable $e) use ($companyId, $batchIds, $userId): void {
                    app(CutoverCommitService::class)->compensate($companyId, $batchIds, $userId, $e);
                })
                ->finally(static function (Batch $jobBatch) use ($lockName, $owner): void {
                    Cache::restoreLock($lockName, $owner)->release();
                })
                ->dispatch();
        } catch (ValidationException $e) {
            $this->compensate($companyId, $batchIds, $userId, $e);

            throw $e;
        } catch (Throwable $e) {
            report($e);
            $this->compensate($companyId, $batchIds, $userId, $e);

            throw new ApiErrorException(500, 'data_migration.commit_failed', __('data_migration.commit.failed'), $e);
        }

        return [
            'group_ulid' => $groupUlid,
            'job_batch_id' => $jobBatch->id,
            'cutover_date' => $cutoverDate,
            'batch_ids' => $batchIds,
        ];
    }

    /**
     * @param  array{group_ulid: string, job_batch_id: string, cutover_date: string, batch_ids: list<int>}  $dispatched
     * @param  array<string, mixed>  $report
     * @return array{
     *     group_ulid: string,
     *     job_batch_id: string|null,
     *     cutover_date: string,
     *     completed: bool,
     *     batches: list<MigrationBatch>,
     *     clearing_39900_summary: list<array<string, mixed>>,
     * }
     */
    private function summarize(array $dispatched, array $report): array
    {
        $fresh = MigrationBatch::query()->whereIn('id', $dispatched['batch_ids'])->orderBy('id')->get()->all();
        $completed = collect($fresh)->every(
            static fn (MigrationBatch $batch): bool => $batch->status === MigrationBatch::STATUS_COMMITTED,
        );

        return [
            'group_ulid' => $dispatched['group_ulid'],
            'job_batch_id' => $dispatched['job_batch_id'],
            'cutover_date' => $dispatched['cutover_date'],
            'completed' => $completed,
            'batches' => $fresh,
            'clearing_39900_summary' => $this->clearingSummary($report),
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return list<array<string, mixed>>
     */
    private function clearingSummary(array $report): array
    {
        return is_array($report['clearing_39900_summary'] ?? null) ? $report['clearing_39900_summary'] : [];
    }

    /**
     * @param  list<MigrationBatch>  $batches
     * @param  list<string>  $batchUlids
     */
    private function markCommitting(
        array $batches,
        string $groupUlid,
        array $batchUlids,
        string $cutoverDate,
        ?int $userId,
    ): void {
        DB::transaction(function () use ($batches, $groupUlid, $batchUlids, $cutoverDate, $userId): void {
            foreach ($batches as $batch) {
                $metadata = is_array($batch->metadata) ? $batch->metadata : [];

                $batch->forceFill([
                    'status' => MigrationBatch::STATUS_COMMITTING,
                    'metadata' => [
                        ...$metadata,
                        'commit' => [
                            'group_ulid' => $groupUlid,
                            'batch_ulids' => $batchUlids,
                            'cutover_date' => $cutoverDate,
                            'started_at' => now()->toIso8601String(),
                            'started_by' => $userId,
                        ],
                    ],
                ])->save();
            }
        });
    }

    /**
     * Gerbang pra-commit: dievaluasi dari laporan dry-run yang baru dijalankan DI DALAM kunci perusahaan.
     *
     * @param  array<string, mixed>  $report
     */
    private function assertCommitReady(array $report): void
    {
        $period = is_array($report['period_check'] ?? null) ? $report['period_check'] : [];
        $nonZeroBranches = [];

        foreach ($this->clearingSummary($report) as $summary) {
            if (bccomp((string) ($summary['net_39900_balance'] ?? '0.00'), '0.00', 2) !== 0) {
                $nonZeroBranches[] = [
                    'branch_id' => $summary['branch_id'] ?? null,
                    'branch_name' => $summary['branch_name'] ?? null,
                    'net_39900_balance' => $summary['net_39900_balance'] ?? null,
                ];
            }
        }

        $ready = (bool) ($report['commit_ready'] ?? false)
            && (int) ($report['error_rows'] ?? 0) === 0
            && (bool) ($period['ok'] ?? false)
            && (bool) ($report['is_balanced'] ?? false)
            && $nonZeroBranches === [];

        if ($ready) {
            return;
        }

        throw new CutoverRejectedException(
            'data_migration.not_commit_ready',
            __('data_migration.not_commit_ready'),
            [
                'error_rows' => (int) ($report['error_rows'] ?? 0),
                'is_balanced' => (bool) ($report['is_balanced'] ?? false),
                'period_check' => $period,
                'non_zero_39900_branches' => $nonZeroBranches,
                'blocking_reason_codes' => $report['blocking_reason_codes'] ?? [],
                'blocking_reasons' => $report['blocking_reasons'] ?? [],
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $report
     * @return list<MigrationBatch>
     */
    private function loadBatches(array $report): array
    {
        $ids = array_map(
            static fn (array $preview): int => (int) $preview['batch_id'],
            is_array($report['batches'] ?? null) ? $report['batches'] : [],
        );

        return MigrationBatch::query()->whereIn('id', $ids)->orderBy('id')->get()->all();
    }

    /**
     * @param  list<string>  $batchUlids
     */
    private function assertCommittableByUlid(int $companyId, array $batchUlids): void
    {
        MigrationBatch::query()
            ->whereIn('ulid', $batchUlids)
            ->where('company_id', $companyId)
            ->get()
            ->each(fn (MigrationBatch $batch) => $this->assertCommittable($batch));
    }

    private function assertCommittable(MigrationBatch $batch): void
    {
        if (! $batch->isPreCommit() || $batch->committed_at !== null || $batch->rolled_back_at !== null) {
            throw ApiErrorException::translated(
                422,
                'data_migration.commit_invalid_status',
                'data_migration.commit_invalid_status',
                ['status' => (string) $batch->status],
            );
        }
    }

    /**
     * Seluruh baris committable harus sudah `committed` sebelum batch ditandai selesai.
     *
     * @param  list<MigrationBatch>  $batches
     */
    private function assertAllRowsCommitted(array $batches): void
    {
        foreach ($batches as $batch) {
            $remaining = MigrationStagingRow::query()
                ->where('migration_batch_id', $batch->id)
                ->whereIn('status', [MigrationStagingRow::STATUS_PENDING, MigrationStagingRow::STATUS_VALID])
                ->count();

            if ($remaining > 0) {
                throw new CutoverRejectedException(
                    'data_migration.commit_rows_pending',
                    __('data_migration.commit.rows_pending', ['count' => $remaining]),
                    ['batch_ulid' => $batch->ulid, 'remaining_rows' => $remaining],
                );
            }
        }
    }
}
