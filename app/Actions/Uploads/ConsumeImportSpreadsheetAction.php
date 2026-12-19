<?php

namespace App\Actions\Uploads;

use App\Models\ChunkedUpload;
use App\Services\DataMigration\SpreadsheetArchiveGuard;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Mengonsumsi token spreadsheet import (#847): mempromosikan berkas temp ke
 * folder proses dalam transaksi, lalu mengembalikannya sebagai UploadedFile
 * sementara untuk importer yang sudah ada. Token ditandai `used` sehingga tidak
 * bisa diputar ulang. Berkas proses dihapus setelah commit (DB::afterCommit),
 * karena spreadsheet hanya dibaca sekali dan tidak disimpan sebagai dokumen.
 * Satu-satunya sumber berkas impor adalah `upload_id`; multipart `file` ditolak
 * di FormRequest (ImportSpreadsheetUploadRequest).
 */
class ConsumeImportSpreadsheetAction
{
    public function __construct(
        private readonly PromoteChunkedUploadAction $promote,
        private readonly ?SpreadsheetArchiveGuard $archiveGuard = null,
    ) {}

    /**
     * @template T
     *
     * @param  callable(UploadedFile): T  $process  Dijalankan di dalam transaksi bisnis.
     * @return T
     */
    public function execute(string $uploadId, callable $process): mixed
    {
        return DB::transaction(function () use ($uploadId, $process) {
            $upload = ChunkedUpload::query()->lockForUpdate()->findOrFail($uploadId);
            $promotedPath = $this->promote->execute($uploadId, 'import_spreadsheet');

            $local = $this->downloadToLocal($promotedPath, (string) $upload->original_name);

            try {
                $result = $process($local);
            } finally {
                @unlink($local->getPathname());
            }

            // Hapus berkas proses hanya setelah commit. Jika transaksi rollback, berkas
            // tetap ada sehingga kompensasi PromoteChunkedUploadAction bisa mengembalikannya.
            DB::afterCommit(fn () => $this->deletePromoted($promotedPath));

            return $result;
        });
    }

    /**
     * Sumber berkas impor dari `upload_id` (chunk upload, token dikonsumsi). Request
     * (ImportSpreadsheetUploadRequest) sudah memastikan token valid.
     *
     * @template T
     *
     * @param  callable(UploadedFile): T  $process
     * @return T
     */
    public function executeFromRequest(Request $request, callable $process): mixed
    {
        return $this->execute($request->string('upload_id')->toString(), $process);
    }

    /**
     * Versi advisory dari executeFromRequest: token `upload_id` dibaca tanpa dikonsumsi.
     *
     * @template T
     *
     * @param  callable(UploadedFile): T  $process
     * @return T
     */
    public function readFromRequest(Request $request, callable $process): mixed
    {
        return $this->withTempFile($request->string('upload_id')->toString(), $process);
    }

    /**
     * Baca berkas temp (status completed) tanpa mengonsumsi token. Dipakai cek struktur
     * advisory agar token tetap bisa dipakai untuk impor setelahnya.
     *
     * @template T
     *
     * @param  callable(UploadedFile): T  $process
     * @return T
     */
    public function withTempFile(string $uploadId, callable $process): mixed
    {
        $upload = ChunkedUpload::query()->findOrFail($uploadId);

        if ($upload->stored_path === null || $upload->stored_path === '') {
            throw new RuntimeException('Upload token is not ready.');
        }

        $local = $this->downloadFrom(
            Storage::disk((string) config('uploads.disk')),
            $upload->stored_path,
            (string) $upload->original_name,
        );

        try {
            return $process($local);
        } finally {
            @unlink($local->getPathname());
        }
    }

    /**
     * Salin berkas proses dari disk aplikasi ke file lokal (stream, tanpa memuat seluruh berkas).
     */
    private function downloadToLocal(string $promotedPath, string $originalName): UploadedFile
    {
        return $this->downloadFrom(
            Storage::disk(PromoteChunkedUploadAction::diskFor('import_spreadsheet')),
            $promotedPath,
            $originalName,
        );
    }

    private function downloadFrom(Filesystem $disk, string $path, string $originalName): UploadedFile
    {
        $stream = $disk->readStream($path);

        if (! is_resource($stream)) {
            throw new RuntimeException('Import spreadsheet file is missing.');
        }

        $local = tempnam(sys_get_temp_dir(), 'import');

        if ($local === false) {
            fclose($stream);

            throw new RuntimeException('Unable to allocate a temporary file for import.');
        }

        try {
            try {
                $target = fopen($local, 'wb');

                if ($target === false) {
                    throw new RuntimeException('Unable to write the temporary import file.');
                }

                try {
                    stream_copy_to_stream($stream, $target);
                } finally {
                    fclose($target);
                }
            } finally {
                fclose($stream);
            }

            $this->assertSafeArchive($local, $originalName);
        } catch (Throwable $exception) {
            @unlink($local);

            throw $exception;
        }

        return new UploadedFile($local, $originalName, null, null, true);
    }

    /**
     * Berkas XLSX adalah ZIP: delegasikan ke guard arsip bersama agar jumlah entry,
     * total ukuran terdekompresi, rasio per-entry/agregat, path traversal, dan
     * XXE/relasi eksternal diperiksa sebelum Excel::import() membuka berkas.
     *
     * @throws ValidationException
     */
    private function assertSafeArchive(string $path, string $originalName): void
    {
        ($this->archiveGuard ?? new SpreadsheetArchiveGuard)->assertSafeArchive($path, $originalName);
    }

    private function deletePromoted(string $promotedPath): void
    {
        Storage::disk(PromoteChunkedUploadAction::diskFor('import_spreadsheet'))->delete($promotedPath);
    }
}
