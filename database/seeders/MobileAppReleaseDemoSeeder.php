<?php

namespace Database\Seeders;

use App\Models\MobileAppRelease;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Mengisi halaman Unduh Aplikasi pada lingkungan demo (#653).
 *
 * Instalasi pelanggan tidak boleh menerima APK demo, jadi seeder ini tidak
 * melakukan apa pun saat APP_ENV=production. Berkas yang diunggah memakai APK
 * hasil build di dist-mobile/* jika tersedia; bila tidak, dibuat arsip zip
 * valid berukuran seperti build produksi (25–40 MB) dengan padding acak
 * deterministik. SHA-256 selalu dihitung dari berkas yang benar-benar
 * disimpan agar cocok dengan halaman unduh.
 */
class MobileAppReleaseDemoSeeder extends Seeder
{
    /**
     * Rentang ukuran berkas pengganti agar tampak seperti build produksi.
     */
    private const MIN_PLACEHOLDER_BYTES = 26 * 1024 * 1024;

    private const MAX_PLACEHOLDER_BYTES = 38 * 1024 * 1024;

    /**
     * Riwayat rilis demo. Kode versi mengikuti pola versi nama: 1.2.0 => 10200.
     *
     * @var list<array{
     *     version_name: string,
     *     version_code: int,
     *     min_supported_version_code: int,
     *     notes: string,
     *     months_ago: int,
     *     release_hour: int,
     *     release_minute: int,
     *     is_active: bool
     * }>
     */
    private const RELEASES = [
        [
            'version_name' => '1.2.0',
            'version_code' => 10200,
            'min_supported_version_code' => 10000,
            'notes' => "Penyempurnaan sinkronisasi data dan tampilan dasbor.\n"
                . 'Perbaikan unggah dokumen pada modul pembelian.',
            'months_ago' => 1,
            'release_hour' => 9,
            'release_minute' => 14,
            'is_active' => true,
        ],
        [
            'version_name' => '1.1.0',
            'version_code' => 10100,
            'min_supported_version_code' => 10000,
            'notes' => "Peningkatan kinerja daftar transaksi dan perbaikan unggah dokumen.\n"
                . 'Penyesuaian tampilan notifikasi persetujuan.',
            'months_ago' => 3,
            'release_hour' => 14,
            'release_minute' => 37,
            'is_active' => false,
        ],
        [
            'version_name' => '1.0.0',
            'version_code' => 10000,
            'min_supported_version_code' => 10000,
            'notes' => "Rilis awal aplikasi mobile ERP.\n"
                . 'Dukungan dasbor, persetujuan, dan pemindaian dokumen.',
            'months_ago' => 6,
            'release_hour' => 16,
            'release_minute' => 5,
            'is_active' => false,
        ],
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            return;
        }

        $disk = (string) config('filesystems.default', 'local');
        $uploaderId = $this->resolveUploaderId();
        $builtApk = $this->resolveBuiltApk();

        foreach (self::RELEASES as $release) {
            $contents = $builtApk ?? $this->buildPlaceholderApk(
                $release['version_name'],
                $release['version_code'],
            );
            $path = sprintf('mobile-app-releases/%d.apk', $release['version_code']);

            Storage::disk($disk)->put($path, $contents);

            $model = MobileAppRelease::updateOrCreate(
                ['version_code' => $release['version_code']],
                [
                    'version_name' => $release['version_name'],
                    'min_supported_version_code' => $release['min_supported_version_code'],
                    'notes' => $release['notes'],
                    'file_path' => $path,
                    'file_size' => strlen($contents),
                    'sha256' => hash('sha256', $contents),
                    'is_active' => $release['is_active'],
                    'uploaded_by' => $uploaderId,
                ],
            );

            $releasedAt = Carbon::now()
                ->subMonths($release['months_ago'])
                ->setTime($release['release_hour'], $release['release_minute']);

            DB::table('mobile_app_releases')
                ->where('id', $model->id)
                ->update([
                    'created_at' => $releasedAt,
                    'updated_at' => $releasedAt,
                ]);
        }
    }

    private function resolveUploaderId(): ?int
    {
        $adminEmail = config('app.admin');

        if (is_string($adminEmail) && $adminEmail !== '') {
            $adminId = User::query()->where('email', $adminEmail)->value('id');

            if (is_numeric($adminId)) {
                return (int) $adminId;
            }
        }

        $fallbackId = User::query()->orderBy('id')->value('id');

        return is_numeric($fallbackId) ? (int) $fallbackId : null;
    }

    private function resolveBuiltApk(): ?string
    {
        $candidates = glob(base_path('dist-mobile/*/app-release.apk')) ?: [];

        foreach ($candidates as $candidate) {
            if (! is_file($candidate)) {
                continue;
            }

            $contents = file_get_contents($candidate);

            if (is_string($contents) && $contents !== '') {
                return $contents;
            }
        }

        return null;
    }

    private function buildPlaceholderApk(string $versionName, int $versionCode): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mobile-app-release');

        if ($path === false) {
            throw new RuntimeException('Tidak dapat membuat berkas sementara untuk APK demo.');
        }

        $contents = null;

        try {
            $zip = new ZipArchive;

            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Tidak dapat membuat arsip APK demo.');
            }

            $zip->addFromString('AndroidManifest.xml', sprintf(
                '<manifest package="com.example.erp" android:versionName="%s" android:versionCode="%d" />',
                $versionName,
                $versionCode,
            ));
            $zip->addFromString(
                'META-INF/release-info.txt',
                sprintf("ERP mobile release\nVersion %s (%d).", $versionName, $versionCode),
            );
            $zip->addFromString('classes.dex', "dex\n035\0");
            $zip->addFromString('META-INF/CERT.RSA', 'demo-placeholder-signature');
            $zip->addFromString('assets/payload.bin', $this->deterministicPadding($versionCode));
            $zip->setCompressionName('assets/payload.bin', ZipArchive::CM_STORE);
            $zip->close();

            $contents = file_get_contents($path);
        } finally {
            @unlink($path);
        }

        if (! is_string($contents) || $contents === '') {
            throw new RuntimeException('Tidak dapat membaca arsip APK demo.');
        }

        return $contents;
    }

    /**
     * Padding acak deterministik agar ukuran dan SHA-256 stabil antar-seed.
     */
    private function deterministicPadding(int $versionCode): string
    {
        $span = self::MAX_PLACEHOLDER_BYTES - self::MIN_PLACEHOLDER_BYTES;
        $length = self::MIN_PLACEHOLDER_BYTES + (crc32('mobile-app-release:' . $versionCode) % ($span + 1));
        $key = hash('sha256', 'mobile-app-release:' . $versionCode, true);

        $padding = openssl_encrypt(
            str_repeat("\0", $length),
            'aes-256-ctr',
            $key,
            OPENSSL_RAW_DATA,
            str_repeat("\0", 16),
        );

        if (! is_string($padding) || strlen($padding) !== $length) {
            throw new RuntimeException('Tidak dapat membuat isi APK pengganti.');
        }

        return $padding;
    }
}
