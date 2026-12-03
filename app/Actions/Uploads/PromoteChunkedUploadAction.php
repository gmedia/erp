<?php

namespace App\Actions\Uploads;

use App\Models\ChunkedUpload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Memindahkan berkas temp ke folder permanen dan menandainya sekali pakai.
 * Harus dipanggil di dalam transaksi bisnis yang sama dengan penyimpanan
 * record, agar kegagalan transaksi tidak meninggalkan token yang sudah "used".
 */
class PromoteChunkedUploadAction
{
    /**
     * @return string path permanen pada disk aplikasi
     */
    public function execute(string $uploadId, string $purpose): string
    {
        return DB::transaction(function () use ($uploadId, $purpose) {
            $upload = ChunkedUpload::query()->lockForUpdate()->findOrFail($uploadId);

            if ($upload->used_at !== null || $upload->status !== ChunkedUpload::STATUS_COMPLETED) {
                throw new RuntimeException('Upload token has already been used or is not ready.');
            }

            if ($upload->purpose !== $purpose) {
                throw new RuntimeException('Upload token purpose does not match.');
            }

            $folder = (string) config('uploads.purposes.' . $purpose . '.folder');
            $extension = pathinfo($upload->original_name, PATHINFO_EXTENSION);
            $target = trim($folder, '/') . '/' . Str::ulid() . ($extension !== '' ? '.' . strtolower($extension) : '');

            $disk = Storage::disk(config('uploads.disk'));
            $disk->move((string) $upload->stored_path, $target);

            $upload->update([
                'status' => ChunkedUpload::STATUS_USED,
                'promoted_path' => $target,
                'used_at' => now(),
            ]);

            return $target;
        });
    }
}
