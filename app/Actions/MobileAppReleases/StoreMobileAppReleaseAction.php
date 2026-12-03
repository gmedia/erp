<?php

namespace App\Actions\MobileAppReleases;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Http\Requests\MobileAppReleases\StoreMobileAppReleaseRequest;
use App\Models\ChunkedUpload;
use App\Models\MobileAppRelease;
use App\Services\MobileApp\ApkStructureInspector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class StoreMobileAppReleaseAction
{
    /**
     * @var array<string, string>
     */
    private const STRUCTURE_MESSAGE_KEYS = [
        ApkStructureInspector::PROBLEM_NOT_ZIP => 'mobile_app_release.apk_not_zip',
        ApkStructureInspector::PROBLEM_MISSING_MANIFEST => 'mobile_app_release.apk_missing_manifest',
        ApkStructureInspector::PROBLEM_MISSING_DEX => 'mobile_app_release.apk_missing_dex',
        ApkStructureInspector::PROBLEM_MISSING_SIGNATURE => 'mobile_app_release.apk_missing_signature',
    ];

    public function __construct(
        private readonly ApkStructureInspector $apkStructureInspector,
        private readonly PromoteChunkedUploadAction $promote,
    ) {}

    /**
     * Validasi struktur APK (#810) dijalankan pada berkas TEMP sebelum promosi.
     * Promosi dan penyimpanan rilis berada dalam satu transaksi: jika APK tidak
     * valid atau bisnis gagal, transaksi di-rollback, token tetap belum terpakai,
     * dan tidak ada berkas permanen yang tertinggal (#836).
     */
    public function execute(StoreMobileAppReleaseRequest $request): MobileAppRelease
    {
        return DB::transaction(function () use ($request) {
            $uploadId = (string) $request->input('apk_upload_id');
            $upload = ChunkedUpload::query()->whereKey($uploadId)->firstOrFail();

            $this->assertValidApk($upload);
            $this->assertVersionCodeIsNewer((int) $request->input('version_code'));

            $sha256 = $this->sha256Of($upload);
            $path = $this->promote->execute($uploadId, 'mobile_app_release_apk');

            return MobileAppRelease::create([
                'version_name' => $request->string('version_name')->toString(),
                'version_code' => (int) $request->input('version_code'),
                'min_supported_version_code' => (int) $request->input('min_supported_version_code'),
                'notes' => $request->filled('notes') ? $request->string('notes')->toString() : null,
                'file_path' => $path,
                'file_size' => (int) $upload->total_size,
                'sha256' => $sha256,
                'is_active' => false,
                'uploaded_by' => $request->user()?->id,
            ]);
        });
    }

    /**
     * Memeriksa struktur APK dari berkas temp. Berkas disalin ke lokal sementara
     * karena ZipArchive membutuhkan path filesystem; salinan dihapus setelahnya.
     */
    private function assertValidApk(ChunkedUpload $upload): void
    {
        if (strtolower(pathinfo($upload->original_name, PATHINFO_EXTENSION)) !== 'apk') {
            throw ValidationException::withMessages([
                'apk_upload_id' => 'The uploaded file must use the .apk extension.',
            ]);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'apk');

        if ($tmp === false) {
            throw new RuntimeException('Unable to allocate a temporary file for APK inspection.');
        }

        try {
            $stream = Storage::disk((string) config('uploads.disk'))->readStream((string) $upload->stored_path);

            if (! is_resource($stream)) {
                throw ValidationException::withMessages([
                    'apk_upload_id' => 'The uploaded file could not be read.',
                ]);
            }

            $out = fopen($tmp, 'wb');

            try {
                stream_copy_to_stream($stream, $out);
            } finally {
                fclose($stream);
                fclose($out);
            }

            $problems = $this->apkStructureInspector->inspect($tmp);

            if ($problems !== []) {
                throw ValidationException::withMessages([
                    'apk_upload_id' => __(self::STRUCTURE_MESSAGE_KEYS[$problems[0]] ?? 'mobile_app_release.apk_not_zip'),
                ]);
            }
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Hash dihitung dari stream disk (bukan path lokal) agar tetap berlaku pada
     * object storage. Berkas tidak dimuat seluruhnya ke memori.
     */
    private function sha256Of(ChunkedUpload $upload): string
    {
        $stream = Storage::disk((string) config('uploads.disk'))->readStream((string) $upload->stored_path);

        if (! is_resource($stream)) {
            throw new RuntimeException('Unable to read the uploaded APK for hashing.');
        }

        $context = hash_init('sha256');

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);

                if ($chunk === false) {
                    break;
                }

                hash_update($context, $chunk);
            }
        } finally {
            fclose($stream);
        }

        return hash_final($context);
    }

    private function assertVersionCodeIsNewer(int $versionCode): void
    {
        $activeVersionCode = MobileAppRelease::query()
            ->where('is_active', true)
            ->max('version_code');

        if ($activeVersionCode === null || $versionCode > (int) $activeVersionCode) {
            return;
        }

        throw ValidationException::withMessages([
            'version_code' => 'The version code must be greater than the active release version code.',
        ]);
    }
}
