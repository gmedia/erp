<?php

namespace App\Actions\Uploads;

use App\Models\ChunkedUpload;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;
use ZipArchive;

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
    /** Batas pengaman dekompresi XLSX (ZIP bomb, CWE-409). */
    private const ZIP_MAX_ENTRIES = 200;

    private const ZIP_MAX_UNCOMPRESSED_BYTES = 100 * 1024 * 1024;

    private const ZIP_MAX_COMPRESSION_RATIO = 100;

    public function __construct(private readonly PromoteChunkedUploadAction $promote) {}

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
     * Berkas XLSX adalah ZIP: tolak sebelum Excel::import() bila jumlah entry, total ukuran
     * terdekompresi, atau rasio kompresi melewati batas (ZIP decompression bomb).
     *
     * @throws ValidationException
     */
    private function assertSafeArchive(string $path, string $originalName): void
    {
        $zip = new ZipArchive;

        // Jangan bergantung pada byte ke-0: ZIP dengan preamble (padding sebelum header) tetap
        // dibuka ZipArchive/PhpSpreadsheet, sehingga wajib melalui pemeriksaan batas yang sama.
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            if (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) === 'xlsx' || $this->hasZipSignature($path)) {
                throw $this->unsafeArchive();
            }

            return;
        }

        try {
            $entries = $zip->numFiles;
            $uncompressed = 0;
            $compressed = 0;

            if ($entries > self::ZIP_MAX_ENTRIES) {
                throw $this->unsafeArchive();
            }

            for ($index = 0; $index < $entries; $index++) {
                $stat = $zip->statIndex($index);

                if ($stat === false || (int) $stat['size'] < 0 || (int) $stat['comp_size'] < 0) {
                    throw $this->unsafeArchive();
                }

                $uncompressed += (int) $stat['size'];
                $compressed += (int) $stat['comp_size'];

                if ($uncompressed > self::ZIP_MAX_UNCOMPRESSED_BYTES) {
                    throw $this->unsafeArchive();
                }
            }

            if ($uncompressed > 0 && ($compressed <= 0 || $uncompressed / $compressed > self::ZIP_MAX_COMPRESSION_RATIO)) {
                throw $this->unsafeArchive();
            }
        } finally {
            $zip->close();
        }
    }

    private function hasZipSignature(string $path): bool
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            return str_starts_with((string) fread($handle, 4), "PK\x03\x04");
        } finally {
            fclose($handle);
        }
    }

    private function unsafeArchive(): ValidationException
    {
        return ValidationException::withMessages(['upload_id' => [__('upload.archive_unsafe')]]);
    }

    private function deletePromoted(string $promotedPath): void
    {
        Storage::disk(PromoteChunkedUploadAction::diskFor('import_spreadsheet'))->delete($promotedPath);
    }
}
