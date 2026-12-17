<?php

namespace App\Actions\DataMigration;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Models\ChunkedUpload;
use App\Models\MigrationBatch;
use App\Services\DataMigration\MigrationFileStorage;
use App\Services\DataMigration\MigrationPresetRegistry;
use App\Services\DataMigration\SpreadsheetArchiveGuard;
use App\Services\DataMigration\SpreadsheetStreamReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Membuat batch cutover dari token chunk upload (T7A-PR2, #1588).
 *
 * Berkas dipromosikan ke disk privat `export_private` (retained pada batch),
 * guard arsip dijalankan sebelum PhpSpreadsheet membuka berkas, header baris 1
 * diinspeksi streaming, lalu `autoMapHeaders()` menghasilkan saran mapping.
 */
final class CreateMigrationBatchAction
{
    public function __construct(
        private readonly PromoteChunkedUploadAction $promote,
        private readonly MigrationPresetRegistry $registry,
        private readonly SpreadsheetStreamReader $reader,
        private readonly SpreadsheetArchiveGuard $guard,
        private readonly MigrationFileStorage $fileStorage,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(int $companyId, ?int $userId, array $data): MigrationBatch
    {
        $uploadId = (string) $data['upload_id'];
        $sourceSystem = (string) $data['source_system'];
        $entityType = (string) $data['entity_type'];
        $providedName = isset($data['name']) && is_string($data['name']) ? trim($data['name']) : '';
        $providedMapping = is_array($data['column_mapping'] ?? null)
            ? $this->registry->normalizeMapping($data['column_mapping'], $entityType)
            : null;

        return DB::transaction(function () use (
            $companyId,
            $userId,
            $uploadId,
            $sourceSystem,
            $entityType,
            $providedName,
            $providedMapping,
        ): MigrationBatch {
            $upload = ChunkedUpload::query()->lockForUpdate()->findOrFail($uploadId);
            $promotedPath = $this->promote->execute($uploadId, MigrationFileStorage::PURPOSE);
            $disk = $this->fileStorage->diskName();
            $sourceHash = $this->fileStorage->hashFile($disk, $promotedPath);
            $filename = (string) $upload->original_name;

            $headers = [];
            $autoMap = [];

            $this->fileStorage->withLocalCopy($disk, $promotedPath, function (string $localPath) use (
                &$headers,
                &$autoMap,
                $filename,
                $sourceSystem,
                $entityType,
            ): void {
                $this->guard->assertSafeArchive($localPath, $filename);
                $headers = $this->reader->readHeaders($localPath, $filename);
                $autoMap = $this->registry->autoMapHeaders($headers, $sourceSystem, $entityType);
            });

            $columnMapping = $providedMapping !== null && $providedMapping !== []
                ? $providedMapping
                : $autoMap['mapping'];

            $cleanHeaders = array_values(array_filter(
                array_map(static fn (mixed $header): string => trim((string) $header), $headers),
                static fn (string $header): bool => $header !== '',
            ));

            $name = $providedName !== '' ? Str::limit($providedName, 150, '') : Str::limit($filename, 150, '');

            return MigrationBatch::query()->create([
                'company_id' => $companyId,
                'created_by' => $userId,
                'name' => $name !== '' ? $name : null,
                'status' => MigrationBatch::STATUS_DRAFT,
                'source_system' => $sourceSystem,
                'entity_type' => $entityType,
                'source_filename' => $filename,
                'source_path' => $promotedPath,
                'source_hash' => $sourceHash,
                'promoted_disk' => $disk,
                'column_mapping' => $columnMapping,
                'detected_headers' => $cleanHeaders,
                'metadata' => [
                    'upload_id' => $upload->id,
                    'mime_type' => $upload->mime_type,
                    'auto_map' => $autoMap,
                ],
            ]);
        });
    }
}
