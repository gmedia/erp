<?php

namespace App\Services\MobileApp;

use ZipArchive;

/**
 * Memeriksa struktur minimal sebuah APK. Verifikasi kriptografis tanda tangan
 * sengaja di luar lingkup: berkas harus berupa ZIP, memuat AndroidManifest.xml
 * dan classes.dex, serta memiliki tanda tangan v1 (META-INF/*.RSA|DSA|EC) atau
 * APK Signing Block v2/v3 (magic "APK Sig Block 42" tepat sebelum central
 * directory).
 */
class ApkStructureInspector
{
    public const PROBLEM_NOT_ZIP = 'not_zip';

    public const PROBLEM_MISSING_MANIFEST = 'missing_manifest';

    public const PROBLEM_MISSING_DEX = 'missing_dex';

    public const PROBLEM_MISSING_SIGNATURE = 'missing_signature';

    private const APK_SIG_BLOCK_MAGIC = 'APK Sig Block 42';

    /**
     * @return list<string> Kode masalah; kosong berarti struktur valid.
     */
    public function inspect(string $path): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return [self::PROBLEM_NOT_ZIP];
        }

        $problems = [];

        if ($zip->locateName('AndroidManifest.xml') === false) {
            $problems[] = self::PROBLEM_MISSING_MANIFEST;
        }

        if ($zip->locateName('classes.dex') === false) {
            $problems[] = self::PROBLEM_MISSING_DEX;
        }

        $hasV1Signature = $this->hasV1Signature($zip);

        $zip->close();

        if (! $hasV1Signature && ! $this->hasSignatureBlock($path)) {
            $problems[] = self::PROBLEM_MISSING_SIGNATURE;
        }

        return $problems;
    }

    private function hasV1Signature(ZipArchive $zip): bool
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);

            if (preg_match('#^META-INF/[^/]+\.(RSA|DSA|EC)$#i', $name) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Susunan akhir berkas: ... [APK Signing Block] [central directory] [EOCD].
     * Offset central directory dibaca dari EOCD; 16 byte magic blok signing
     * harus berada tepat sebelum offset tersebut. Hanya membaca jendela kecil
     * di ujung berkas, bukan seluruh APK.
     */
    private function hasSignatureBlock(string $path): bool
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            $size = (int) filesize($path);
            $window = min($size, 22 + 65535);

            fseek($handle, $size - $window);
            $tail = (string) fread($handle, $window);

            $eocdPosition = strrpos($tail, "PK\x05\x06");

            if ($eocdPosition === false || $eocdPosition + 22 > strlen($tail)) {
                return false;
            }

            $unpacked = unpack('V', substr($tail, $eocdPosition + 16, 4));
            $centralDirectoryOffset = is_array($unpacked) ? (int) $unpacked[1] : 0;
            $magicLength = strlen(self::APK_SIG_BLOCK_MAGIC);

            if ($centralDirectoryOffset < $magicLength || $centralDirectoryOffset > $size) {
                return false;
            }

            fseek($handle, $centralDirectoryOffset - $magicLength);

            return fread($handle, $magicLength) === self::APK_SIG_BLOCK_MAGIC;
        } finally {
            fclose($handle);
        }
    }
}
