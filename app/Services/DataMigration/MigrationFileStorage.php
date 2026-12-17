<?php

namespace App\Services\DataMigration;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Akses berkas spreadsheet cutover pada disk privat (`export_private`) yang
 * dipromosikan dari chunk upload (T7A-PR2, #1588).
 */
final class MigrationFileStorage
{
    public const PURPOSE = 'migration_cutover_spreadsheet';

    public function diskName(): string
    {
        return PromoteChunkedUploadAction::diskFor(self::PURPOSE);
    }

    public function hashFile(string $disk, string $path): string
    {
        $stream = Storage::disk($disk)->readStream($path);

        if (! is_resource($stream)) {
            throw $this->missingFile();
        }

        $context = hash_init('sha256');

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 8192);

                if ($chunk === false) {
                    throw $this->missingFile();
                }

                hash_update($context, $chunk);
            }
        } finally {
            fclose($stream);
        }

        return hash_final($context);
    }

    /**
     * Salin berkas disk ke file lokal sementara (streaming), jalankan callback, lalu bersihkan.
     *
     * @template T
     *
     * @param  callable(string): T  $callback
     * @return T
     */
    public function withLocalCopy(string $disk, string $path, callable $callback): mixed
    {
        $stream = Storage::disk($disk)->readStream($path);

        if (! is_resource($stream)) {
            throw $this->missingFile();
        }

        $localPath = tempnam(sys_get_temp_dir(), 'dm_');

        if ($localPath === false) {
            fclose($stream);

            throw $this->missingFile();
        }

        try {
            $output = fopen($localPath, 'wb');

            if ($output === false) {
                throw $this->missingFile();
            }

            try {
                if (stream_copy_to_stream($stream, $output) === false) {
                    throw $this->missingFile();
                }
            } finally {
                fclose($output);
            }

            return $callback($localPath);
        } finally {
            fclose($stream);
            @unlink($localPath);
        }
    }

    private function missingFile(): ValidationException
    {
        return ValidationException::withMessages([
            'upload_id' => [__('data_migration.source_file_missing')],
        ]);
    }
}
