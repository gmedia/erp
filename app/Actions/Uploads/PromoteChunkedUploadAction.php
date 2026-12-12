<?php

namespace App\Actions\Uploads;

use App\Models\ChunkedUpload;
use App\Support\BrandingStorage;
use App\Support\ExportStorage;
use App\Support\Uploads\UploadPurposePolicy;
use Illuminate\Contracts\Filesystem\Filesystem;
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
     * Disk tujuan permanen per purpose. `export` mengikuti disk ekspor aplikasi
     * (ExportStorage) agar berkas yang dipromosikan bisa diunduh lewat URL yang sama.
     * `export_private` memakai disk privat (tanpa URL publik) untuk berkas sensitif seperti
     * lampiran tagihan vendor dari portal.
     */
    public static function diskFor(string $purpose): string
    {
        return match (config('uploads.purposes.' . $purpose . '.disk')) {
            'export' => ExportStorage::diskName(),
            'export_private' => ExportStorage::privateDiskName(),
            'branding' => BrandingStorage::diskName(),
            default => (string) config('uploads.disk'),
        };
    }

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
        $target = trim($folder, '/') . '/' . Str::ulid() . '.' . $this->safeExtension($upload, $purpose);

        $sourceName = (string) config('uploads.disk');
        $targetName = self::diskFor($purpose);
        $sourceDisk = Storage::disk($sourceName);
        $targetDisk = Storage::disk($targetName);
        $source = (string) $upload->stored_path;
        $this->transfer($sourceDisk, $source, $targetDisk, $target, $sourceName === $targetName);

        // Kompensasi didaftarkan di level transaksi bisnis (BUKAN di DB::transaction
        // bersarang yang di-commit: callback rollback pada level itu ikut hilang).
        // Jika bisnis rollback, berkas dikembalikan ke temp dan token kembali completed.
        DB::afterRollBack(function () use ($sourceDisk, $source, $targetDisk, $target, $sourceName, $targetName) {
            if ($targetDisk->exists($target) && ! $sourceDisk->exists($source)) {
                $this->transfer($targetDisk, $target, $sourceDisk, $source, $sourceName === $targetName);
            }
        });

        $upload->update([
            'status' => ChunkedUpload::STATUS_USED,
            'promoted_path' => $target,
            'used_at' => now(),
        ]);

        return $target;
    }

    /**
     * Ekstensi target hanya berasal dari allowlist purpose (bukan nama asli mentah);
     * bila tidak cocok, jatuh ke `bin` agar berkas tidak pernah dilayani sebagai tipe aktif.
     */
    private function safeExtension(ChunkedUpload $upload, string $purpose): string
    {
        $extension = UploadPurposePolicy::extensionOf((string) $upload->original_name);

        return in_array($extension, UploadPurposePolicy::allowedExtensions($purpose), true) ? $extension : 'bin';
    }

    /**
     * Pindahkan berkas antar disk. Disk sama memakai move atomik; disk berbeda
     * menyalin dulu lalu menghapus sumber, sehingga sumber tidak hilang bila salin gagal.
     */
    private function transfer(Filesystem $from, string $fromPath, Filesystem $to, string $toPath, bool $sameDisk): void
    {
        if ($sameDisk) {
            // move() pada disk throw=false mengembalikan false tanpa exception; wajib dicek.
            if ($from->move($fromPath, $toPath) !== true || ! $to->exists($toPath)) {
                throw new RuntimeException('Gagal memindahkan berkas upload ke folder permanen.');
            }

            return;
        }

        $stream = $from->readStream($fromPath);

        if (! is_resource($stream)) {
            throw new RuntimeException('Berkas sumber upload tidak ditemukan.');
        }

        try {
            $written = $to->writeStream($toPath, $stream);
        } finally {
            fclose($stream);
        }

        if ($written !== true || ! $to->exists($toPath)) {
            throw new RuntimeException('Gagal menyalin berkas upload ke folder permanen.');
        }

        $from->delete($fromPath);
    }
}
