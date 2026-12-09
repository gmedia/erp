<?php

namespace App\Actions\Uploads;

use App\Models\ChunkedUpload;
use App\Support\Uploads\SafeSvgValidator;
use App\Support\Uploads\UploadPurposePolicy;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

class CompleteChunkedUploadAction
{
    /**
     * Menggabungkan potongan secara streaming ke disk object storage aplikasi,
     * lalu memvalidasi ukuran dan MIME dari isi berkas (bukan nama/klien).
     */
    public function execute(ChunkedUpload $upload): ChunkedUpload
    {
        if ($upload->status === ChunkedUpload::STATUS_COMPLETED) {
            return $upload;
        }

        if ($upload->status !== ChunkedUpload::STATUS_UPLOADING) {
            throw new InvalidArgumentException('Upload is no longer accepting chunks.');
        }

        if ($upload->received_chunks < $upload->total_chunks) {
            throw new InvalidArgumentException('Not all chunks have been received.');
        }

        $chunksDisk = Storage::disk(config('uploads.chunks_disk'));
        $targetDisk = Storage::disk(config('uploads.disk'));
        $targetPath = config('uploads.temp_directory') . '/' . $upload->id;
        $chunkDirectory = config('uploads.chunk_directory') . '/' . $upload->id;

        $tmpFile = tempnam(sys_get_temp_dir(), 'upl');

        if ($tmpFile === false) {
            throw new RuntimeException('Unable to allocate a temporary file for merging.');
        }

        try {
            $this->mergeChunks($chunksDisk, $chunkDirectory, $upload->total_chunks, $tmpFile);

            $size = filesize($tmpFile);

            if ($size !== $upload->total_size) {
                throw new InvalidArgumentException('Merged file size does not match the declared size.');
            }

            $mime = $this->detectMime($tmpFile);
            $purpose = $this->purposeConfig($upload->purpose);

            // Ekstensi (dari nama asli) DAN MIME hasil finfo wajib sama-sama ada di allowlist:
            // polyglot (header JPEG + .html/.php) gagal di salah satunya.
            if (! in_array($upload->purpose, UploadPurposePolicy::availablePurposes(), true)) {
                throw new InvalidArgumentException('Unknown upload purpose.');
            }

            if (! UploadPurposePolicy::isExtensionAllowed($upload->purpose, (string) $upload->original_name)) {
                throw new InvalidArgumentException(__('upload.extension_not_allowed', [
                    'extensions' => implode(', ', UploadPurposePolicy::allowedExtensions($upload->purpose)),
                ]));
            }

            if (! in_array($mime, $purpose['mimes'], true)) {
                throw new InvalidArgumentException('File content type is not allowed for this upload.');
            }

            if ($size > $purpose['max_kb'] * 1024) {
                throw new InvalidArgumentException(__('upload.file_too_large', [
                    'mb' => (int) floor($purpose['max_kb'] / 1024),
                ]));
            }

            $this->assertSafeSvg($upload, $mime, $tmpFile);

            $stream = fopen($tmpFile, 'rb');

            if ($stream === false) {
                throw new RuntimeException('Gagal membaca aliran berkas gabungan.');
            }

            try {
                // Disk dengan throw=false mengembalikan false tanpa exception; wajib dicek.
                $written = $targetDisk->writeStream($targetPath, $stream);
            } finally {
                fclose($stream);
            }

            if ($written !== true || ! $targetDisk->exists($targetPath)) {
                // Token TIDAK ditandai completed bila berkas tidak benar-benar tersimpan.
                throw new RuntimeException('Berkas gagal disimpan ke penyimpanan tujuan.');
            }

            $upload->update([
                'status' => ChunkedUpload::STATUS_COMPLETED,
                'mime_type' => $mime,
                'stored_path' => $targetPath,
            ]);

            $chunksDisk->deleteDirectory($chunkDirectory);

            return $upload->refresh();
        } finally {
            @unlink($tmpFile);
        }
    }

    /**
     * SVG (ekstensi .svg atau MIME image/svg+xml) wajib lolos SafeSvgValidator (CWE-79).
     */
    private function assertSafeSvg(ChunkedUpload $upload, string $mime, string $path): void
    {
        $isSvg = UploadPurposePolicy::extensionOf((string) $upload->original_name) === 'svg'
            || $mime === 'image/svg+xml';

        if (! $isSvg) {
            return;
        }

        $contents = file_get_contents($path);

        if ($contents === false || ! SafeSvgValidator::isSafe($contents)) {
            throw new InvalidArgumentException(__('upload.svg_unsafe'));
        }
    }

    /**
     * @return array{folder: string, extensions: list<string>, mimes: list<string>, max_kb: int}
     */
    private function purposeConfig(string $purpose): array
    {
        $config = config('uploads.purposes.' . $purpose);

        if (! is_array($config)) {
            throw new InvalidArgumentException('Unknown upload purpose.');
        }

        return $config;
    }

    private function mergeChunks(Filesystem $disk, string $directory, int $totalChunks, string $target): void
    {
        $out = fopen($target, 'wb');

        if ($out === false) {
            throw new RuntimeException('Unable to open the merge target.');
        }

        try {
            for ($index = 0; $index < $totalChunks; $index++) {
                $chunkPath = $directory . '/' . $index;

                if (! $disk->exists($chunkPath)) {
                    throw new InvalidArgumentException('Potongan ke-' . $index . ' tidak ditemukan di penyimpanan.');
                }

                $in = $disk->readStream($chunkPath);

                if (! is_resource($in)) {
                    throw new RuntimeException('Gagal membaca aliran potongan ke-' . $index . '.');
                }

                try {
                    stream_copy_to_stream($in, $out);
                } finally {
                    fclose($in);
                }
            }
        } finally {
            fclose($out);
        }
    }

    private function detectMime(string $path): string
    {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);

        if ($finfo === false) {
            throw new RuntimeException('Unable to inspect file content.');
        }

        try {
            $mime = finfo_file($finfo, $path);
        } finally {
            finfo_close($finfo);
        }

        return is_string($mime) ? $mime : 'application/octet-stream';
    }
}
