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
 *
 * Perpindahan berkas BUKAN bagian dari transaksi DB, jadi jika transaksi bisnis
 * gagal setelah promosi, berkas dikembalikan ke lokasi temp (kompensasi via
 * afterRollBack) agar token bisa dipakai ulang dan tidak ada berkas permanen yatim (#826).
 */
class PromoteChunkedUploadAction
{
    /**
     * @return string path permanen pada disk aplikasi
     */
    public function execute(string $uploadId, string $purpose): string
    {
        // Harus berjalan di dalam transaksi bisnis (lockForUpdate + kompensasi). Jika
        // dipanggil tanpa transaksi, bungkus sendiri agar lock tetap berlaku.
        if (DB::transactionLevel() > 0) {
            return $this->promote($uploadId, $purpose);
        }

        return DB::transaction(fn () => $this->promote($uploadId, $purpose));
    }

    private function promote(string $uploadId, string $purpose): string
    {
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
        $source = (string) $upload->stored_path;
        $disk->move($source, $target);

        // Kompensasi didaftarkan di level transaksi bisnis (BUKAN di DB::transaction
        // bersarang yang di-commit: callback rollback pada level itu ikut hilang).
        // Jika bisnis rollback, berkas dikembalikan ke temp dan token kembali completed.
        DB::afterRollBack(function () use ($disk, $source, $target) {
            if ($disk->exists($target) && ! $disk->exists($source)) {
                $disk->move($target, $source);
            }
        });

        $upload->update([
            'status' => ChunkedUpload::STATUS_USED,
            'promoted_path' => $target,
            'used_at' => now(),
        ]);

        return $target;
    }
}
