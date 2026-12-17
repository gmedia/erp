<?php

namespace App\Actions\DataMigration;

use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Services\DataMigration\MigrationFileStorage;
use App\Services\DataMigration\MigrationPresetRegistry;
use App\Services\DataMigration\MigrationRowNormalizer;
use App\Services\DataMigration\SpreadsheetArchiveGuard;
use App\Services\DataMigration\SpreadsheetStreamReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Streaming staging batch cutover (T7A-PR2, #1588).
 *
 * Membaca berkas batch dalam potongan 1.000 baris (`WithChunkReading`/IReadFilter),
 * menormalkan nilai sesuai `column_mapping`, memvalidasi aturan field, lalu
 * bulk-insert ke `migration_staging_rows` per 1.000 baris. Re-run idempoten:
 * baris staging lama dihapus dan diganti dalam transaksi yang sama selama batch
 * masih berstatus pra-commit.
 */
final class StageMigrationBatchAction
{
    public const INSERT_CHUNK_SIZE = 1000;

    public function __construct(
        private readonly MigrationPresetRegistry $registry,
        private readonly SpreadsheetStreamReader $reader,
        private readonly SpreadsheetArchiveGuard $guard,
        private readonly MigrationRowNormalizer $normalizer,
        private readonly MigrationFileStorage $fileStorage,
    ) {}

    public function execute(
        MigrationBatch $batch,
        ?array $columnMapping = null,
        ?string $entityType = null,
        ?string $sourceSystem = null,
    ): MigrationBatch {
        return DB::transaction(function () use ($batch, $columnMapping, $entityType, $sourceSystem): MigrationBatch {
            /** @var MigrationBatch $locked */
            $locked = MigrationBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $this->assertStageable($locked);

            $resolvedEntityType = $entityType ?? $locked->entity_type;

            if (! is_string($resolvedEntityType) || $resolvedEntityType === '') {
                throw ValidationException::withMessages([
                    'entity_type' => [__('data_migration.entity_type_required')],
                ]);
            }

            $resolvedSourceSystem = $sourceSystem
                ?? $locked->source_system
                ?? MigrationPresetRegistry::SOURCE_EXCEL_STANDARD;

            if (! in_array($resolvedEntityType, MigrationPresetRegistry::ENTITY_TYPES, true)) {
                throw ValidationException::withMessages([
                    'entity_type' => [__('data_migration.entity_type_invalid')],
                ]);
            }

            $inputMapping = $this->resolveInputMapping(
                $locked,
                $columnMapping,
                $resolvedSourceSystem,
                $resolvedEntityType,
            );
            $mapping = $this->registry->normalizeMapping($inputMapping, $resolvedEntityType);
            $disk = $locked->promoted_disk ?: $this->fileStorage->diskName();
            $sourcePath = (string) $locked->source_path;
            $filename = (string) $locked->source_filename;

            if ($sourcePath === '') {
                throw ValidationException::withMessages([
                    'upload_id' => [__('data_migration.source_file_missing')],
                ]);
            }

            $batch = $this->fileStorage->withLocalCopy($disk, $sourcePath, function (string $localPath) use (
                $locked,
                $mapping,
                $resolvedEntityType,
                $resolvedSourceSystem,
                $filename,
            ): MigrationBatch {
                $this->guard->assertSafeArchive($localPath, $filename);
                $headers = $this->reader->readHeaders($localPath, $filename);
                $columnIndexByField = $this->resolveColumnIndexes($headers, $mapping, $resolvedEntityType);
                $missingSourceFields = $this->missingSourceFields($headers, $mapping, $resolvedEntityType);

                MigrationStagingRow::query()->where('migration_batch_id', $locked->id)->delete();

                $schemaFields = $this->registry->canonicalFields($resolvedEntityType);
                $now = now();
                $nowString = $now->toDateTimeString();
                $buffer = [];
                $totalRows = 0;
                $validRows = 0;
                $invalidRows = 0;

                $streamedRows = $this->reader->streamRows($localPath, $filename, SpreadsheetStreamReader::CHUNK_SIZE);

                foreach ($streamedRows as $row) {
                    $cells = $row['cells'];
                    $rawValues = [];

                    foreach ($schemaFields as $field) {
                        $index = $columnIndexByField[$field] ?? null;
                        $rawValues[$field] = $index !== null ? ($cells[$index] ?? null) : null;
                    }

                    $normalized = $this->normalizer->normalize($rawValues, $resolvedEntityType, $missingSourceFields);
                    $errors = $normalized['errors'];
                    $isValid = $errors === [];
                    $status = $isValid ? MigrationStagingRow::STATUS_VALID : MigrationStagingRow::STATUS_INVALID;

                    $buffer[] = [
                        'ulid' => (string) Str::ulid(),
                        'migration_batch_id' => $locked->id,
                        'company_id' => $locked->company_id,
                        'row_number' => $row['row_number'],
                        'entity_type' => $resolvedEntityType,
                        'status' => $status,
                        'payload' => json_encode($normalized['payload'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'normalized_payload' => json_encode(
                            $normalized['normalized'],
                            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
                        ),
                        'errors' => json_encode($errors, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'validation_errors' => json_encode($errors, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'validated_at' => $nowString,
                        'committed_at' => null,
                        'created_at' => $nowString,
                        'updated_at' => $nowString,
                    ];

                    $totalRows++;

                    if ($isValid) {
                        $validRows++;
                    } else {
                        $invalidRows++;
                    }

                    if (count($buffer) >= self::INSERT_CHUNK_SIZE) {
                        DB::table('migration_staging_rows')->insert($buffer);
                        $buffer = [];
                    }
                }

                if ($buffer !== []) {
                    DB::table('migration_staging_rows')->insert($buffer);
                }

                $cleanHeaders = array_values(array_filter(
                    array_map(static fn (mixed $header): string => trim((string) $header), $headers),
                    static fn (string $header): bool => $header !== '',
                ));

                $metadata = is_array($locked->metadata) ? $locked->metadata : [];
                $metadata['staged_at'] = $now->toIso8601String();

                $locked->update([
                    'source_system' => $resolvedSourceSystem,
                    'entity_type' => $resolvedEntityType,
                    'column_mapping' => $mapping,
                    'detected_headers' => $cleanHeaders,
                    'total_rows' => $totalRows,
                    'valid_rows' => $validRows,
                    'invalid_rows' => $invalidRows,
                    'status' => MigrationBatch::STATUS_STAGED,
                    'metadata' => $metadata,
                ]);

                return $locked->refresh();
            });

            return $batch;
        });
    }

    private function assertStageable(MigrationBatch $batch): void
    {
        if (! $batch->isPreCommit() || $batch->committed_at !== null || $batch->rolled_back_at !== null) {
            throw ValidationException::withMessages([
                'status' => [__('data_migration.batch_locked')],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>|null  $columnMapping
     * @return array<int|string, mixed>
     */
    private function resolveInputMapping(
        MigrationBatch $batch,
        ?array $columnMapping,
        string $sourceSystem,
        string $entityType,
    ): array {
        if ($columnMapping !== null) {
            return $columnMapping;
        }

        $stored = is_array($batch->column_mapping) ? $batch->column_mapping : [];

        if ($stored === [] && is_array($batch->detected_headers) && $batch->detected_headers !== []) {
            return $this->registry->autoMapHeaders($batch->detected_headers, $sourceSystem, $entityType)['mapping'];
        }

        return $stored;
    }

    /**
     * @param  list<string>  $headers
     * @param  array<string, string>  $mapping
     * @return array<string, int>
     */
    private function resolveColumnIndexes(array $headers, array $mapping, string $entityType): array
    {
        $headerIndexes = $this->headerIndexes($headers);
        $indexes = [];

        foreach ($this->registry->canonicalFields($entityType) as $field) {
            if (! isset($mapping[$field])) {
                continue;
            }

            $normalized = $this->registry->normalizeHeader($mapping[$field]);

            if (isset($headerIndexes[$normalized])) {
                $indexes[$field] = $headerIndexes[$normalized];
            }
        }

        return $indexes;
    }

    /**
     * @param  list<string>  $headers
     * @param  array<string, string>  $mapping
     * @return list<string>
     */
    private function missingSourceFields(array $headers, array $mapping, string $entityType): array
    {
        $headerIndexes = $this->headerIndexes($headers);
        $missing = [];

        foreach ($this->registry->canonicalFields($entityType) as $field) {
            if (! isset($mapping[$field])) {
                continue;
            }

            $normalized = $this->registry->normalizeHeader($mapping[$field]);

            if (! isset($headerIndexes[$normalized])) {
                $missing[] = $field;
            }
        }

        return $missing;
    }

    /**
     * @param  list<string>  $headers
     * @return array<string, int>
     */
    private function headerIndexes(array $headers): array
    {
        $indexes = [];

        foreach ($headers as $index => $header) {
            $normalized = $this->registry->normalizeHeader((string) $header);

            if ($normalized !== '' && ! isset($indexes[$normalized])) {
                $indexes[$normalized] = $index;
            }
        }

        return $indexes;
    }
}
