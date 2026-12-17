<?php

namespace App\Http\Resources\DataMigration;

use App\Models\MigrationStagingRow;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Baris staging batch cutover (T7A-PR2, #1588).
 *
 * @property MigrationStagingRow $resource
 *
 * @mixin MigrationStagingRow
 */
class MigrationStagingRowResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $row = $this->resource;

        return [
            'id' => $row->id,
            'ulid' => $row->ulid,
            'migration_batch_id' => $row->migration_batch_id,
            'company_id' => $row->company_id,
            'row_number' => $row->row_number,
            'entity_type' => $row->entity_type,
            'status' => $row->status,
            'is_valid' => $row->status === MigrationStagingRow::STATUS_VALID,
            'payload' => $row->payload ?? [],
            'normalized_payload' => $row->normalized_payload ?? [],
            'errors' => $row->errors ?? [],
            'validation_errors' => $row->validation_errors ?? [],
            'validated_at' => $row->validated_at?->toIso8601String(),
            'committed_at' => $row->committed_at?->toIso8601String(),
            'created_at' => $row->created_at?->toIso8601String(),
            'updated_at' => $row->updated_at?->toIso8601String(),
        ];
    }
}
