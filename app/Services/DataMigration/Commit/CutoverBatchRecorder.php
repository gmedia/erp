<?php

namespace App\Services\DataMigration\Commit;

use App\Models\MigrationBatch;
use App\Models\MigrationBatchRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * Mencatat setiap record yang dibuat/diubah commit cutover ke `migration_batch_records` (T7A-PR4, #1600),
 * sehingga rollback dua tingkat dapat menelusuri dan membalik persis apa yang ditulis batch.
 */
final class CutoverBatchRecorder
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        MigrationBatch $batch,
        Model $model,
        ?int $userId,
        string $action = MigrationBatchRecord::ACTION_CREATED,
        array $metadata = [],
    ): MigrationBatchRecord {
        return MigrationBatchRecord::query()->create([
            'migration_batch_id' => $batch->id,
            'company_id' => $batch->company_id,
            'record_type' => $model->getMorphClass(),
            'record_id' => $model->getKey(),
            'book_code' => MigrationBatchRecord::BOOK_CODE_STATUTORY,
            'action' => $action,
            'metadata' => $metadata === [] ? null : $metadata,
            'created_by' => $userId,
        ]);
    }
}
