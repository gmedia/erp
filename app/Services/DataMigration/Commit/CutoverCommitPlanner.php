<?php

namespace App\Services\DataMigration\Commit;

use App\Jobs\DataMigration\CommitMigrationBatchChunkJob;
use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Services\DataMigration\Concerns\ReadsCutoverPayload;
use App\Services\DataMigration\MigrationPresetRegistry;

/**
 * Merencanakan potongan job commit cutover (T7A-PR4, #1600).
 *
 * Urutan deterministik: master, buku besar, AR, AP, persediaan, aset tetap (lalu id batch). Setiap batch dipotong
 * 500 baris per job. Pengecualian `gl_opening_balances`: satu jurnal harus seimbang per cabang sehingga seluruh
 * baris satu cabang diproses di SATU job (dipecah per cabang, bukan per 500 baris).
 */
final class CutoverCommitPlanner
{
    use ReadsCutoverPayload;

    public const CHUNK_SIZE = 500;

    /**
     * @var list<string>
     */
    private const ENTITY_ORDER = [
        MigrationPresetRegistry::ENTITY_CUSTOMERS,
        MigrationPresetRegistry::ENTITY_SUPPLIERS,
        MigrationPresetRegistry::ENTITY_PRODUCTS,
        MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES,
        MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES,
        MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS,
        MigrationPresetRegistry::ENTITY_OPENING_INVENTORY,
        MigrationPresetRegistry::ENTITY_FIXED_ASSETS,
    ];

    /**
     * @param  list<MigrationBatch>  $batches
     * @return list<CommitMigrationBatchChunkJob>
     */
    public function plan(int $companyId, ?int $userId, string $cutoverDate, array $batches): array
    {
        usort(
            $batches,
            fn (MigrationBatch $a, MigrationBatch $b): int => [$this->order($a), $a->id]
                <=> [$this->order($b), $b->id],
        );

        $jobs = [];

        foreach ($batches as $batch) {
            foreach ($this->rowGroups($batch, $companyId) as $rowIds) {
                $jobs[] = new CommitMigrationBatchChunkJob(
                    $companyId,
                    (int) $batch->id,
                    $rowIds,
                    $cutoverDate,
                    $userId,
                );
            }
        }

        return $jobs;
    }

    private function order(MigrationBatch $batch): int
    {
        $position = array_search((string) $batch->entity_type, self::ENTITY_ORDER, true);

        return $position === false ? count(self::ENTITY_ORDER) : $position;
    }

    /**
     * @return list<list<int>>
     */
    private function rowGroups(MigrationBatch $batch, int $companyId): array
    {
        $query = MigrationStagingRow::query()
            ->where('migration_batch_id', $batch->id)
            ->whereIn('status', [MigrationStagingRow::STATUS_PENDING, MigrationStagingRow::STATUS_VALID])
            ->orderBy('row_number')
            ->orderBy('id');

        if ($batch->entity_type !== MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES) {
            return array_chunk(
                $query->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all(),
                self::CHUNK_SIZE,
            );
        }

        $branches = $this->loadBranches($companyId);
        $groups = [];

        foreach ($query->cursor() as $row) {
            $result = $this->resolveBranch($this->rowPayload($row), $branches);
            $branchId = $result['ok'] && isset($result['branch']) ? (int) $result['branch']->id : 0;
            $groups[$branchId][] = (int) $row->id;
        }

        ksort($groups, SORT_NUMERIC);

        return array_values($groups);
    }
}
