<?php

namespace App\Actions\Uploads;

use App\Models\ChunkedUpload;
use Illuminate\Support\Facades\Storage;

class CleanupChunkedUploadsAction
{
    /**
     * Menghapus potongan, berkas temp, dan record upload yang sudah kedaluwarsa.
     * Berkas yang sudah dipindah ke folder permanen (promoted_path) tidak disentuh.
     *
     * @return array{uploads_deleted: int, chunk_dirs_deleted: int, temp_files_deleted: int}
     */
    public function execute(bool $dryRun = false): array
    {
        $stats = ['uploads_deleted' => 0, 'chunk_dirs_deleted' => 0, 'temp_files_deleted' => 0];
        $chunksDisk = Storage::disk(config('uploads.chunks_disk'));
        $targetDisk = Storage::disk(config('uploads.disk'));

        ChunkedUpload::query()
            ->where('expires_at', '<', now())
            ->whereNull('used_at')
            ->chunkById(100, function ($uploads) use ($chunksDisk, $targetDisk, $dryRun, &$stats) {
                foreach ($uploads as $upload) {
                    $chunkDirectory = config('uploads.chunk_directory') . '/' . $upload->id;

                    if ($chunksDisk->directoryExists($chunkDirectory)) {
                        $stats['chunk_dirs_deleted']++;

                        if (! $dryRun) {
                            $chunksDisk->deleteDirectory($chunkDirectory);
                        }
                    }

                    if ($upload->stored_path !== null && $targetDisk->exists($upload->stored_path)) {
                        $stats['temp_files_deleted']++;

                        if (! $dryRun) {
                            $targetDisk->delete($upload->stored_path);
                        }
                    }

                    $stats['uploads_deleted']++;

                    if (! $dryRun) {
                        $upload->delete();
                    }
                }
            }, 'id');

        return $stats;
    }
}
