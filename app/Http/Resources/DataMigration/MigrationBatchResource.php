<?php

namespace App\Http\Resources\DataMigration;

use App\Models\MigrationBatch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Batch cutover migrasi data (T7A-PR2, #1588). URL publik memakai `ulid`.
 *
 * @property MigrationBatch $resource
 *
 * @mixin MigrationBatch
 */
class MigrationBatchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $batch = $this->resource;
        $metadata = is_array($batch->metadata) ? $batch->metadata : [];
        $stagingCount = $batch->getAttribute('staging_rows_count');

        return [
            'id' => $batch->id,
            'ulid' => $batch->ulid,
            'company_id' => $batch->company_id,
            'created_by' => $batch->created_by,
            'name' => $batch->name,
            'status' => $batch->status,
            'source_system' => $batch->source_system,
            'entity_type' => $batch->entity_type,
            'source_filename' => $batch->source_filename,
            'source_path' => $batch->source_path,
            'upload_path' => $batch->source_path,
            'source_hash' => $batch->source_hash,
            'promoted_disk' => $batch->promoted_disk,
            'detected_headers' => $batch->detected_headers ?? [],
            'column_mapping' => $batch->column_mapping ?? [],
            'auto_map' => $metadata['auto_map'] ?? null,
            'total_rows' => (int) $batch->total_rows,
            'valid_rows' => (int) $batch->valid_rows,
            'invalid_rows' => (int) $batch->invalid_rows,
            'error_rows' => (int) $batch->invalid_rows,
            'staging_rows_count' => $stagingCount !== null ? (int) $stagingCount : null,
            'committed_at' => $batch->committed_at?->toIso8601String(),
            'rolled_back_at' => $batch->rolled_back_at?->toIso8601String(),
            'dry_run_report' => $batch->dry_run_report,
            'dry_run_at' => $batch->dry_run_at?->toIso8601String(),
            'metadata' => $metadata,
            'company' => $this->whenLoaded('company', fn (): array => $batch->company->only(['id', 'name'])),
            'creator' => $this->whenLoaded('creator', fn (): ?array => $batch->creator?->only(['id', 'name'])),
            'created_at' => $batch->created_at?->toIso8601String(),
            'updated_at' => $batch->updated_at?->toIso8601String(),
        ];
    }
}
