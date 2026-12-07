<?php

namespace App\Support\Privacy;

/**
 * Helper PII untuk UU PDP (T3A-PR1, #1035).
 *
 * - Plaintext tidak pernah disimpan; nilai dinormalkan (hanya digit) lalu dienkripsi.
 * - Tampilan memakai 4 digit terakhir yang di-mask.
 * - Blind index HMAC dipakai untuk cek duplikasi tanpa membuka plaintext.
 */
final class PiiMasker
{
    /**
     * Menyisakan hanya digit 0-9 (menghapus spasi, titik, tanda hubung, dan pemisah lain).
     */
    public static function normalizeDigits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }

    /**
     * 4 digit terakhir dari nilai yang sudah dinormalkan. Null bila kosong.
     */
    public static function extractLast4(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $digits = self::normalizeDigits($value);

        if ($digits === '') {
            return null;
        }

        return substr($digits, -4);
    }

    /**
     * Mask tampilan, mis. `************1234` untuk panjang 16. Null bila last4 kosong.
     */
    public static function mask(?string $last4, int $totalLength = 16): ?string
    {
        if ($last4 === null || $last4 === '') {
            return null;
        }

        $visible = substr($last4, -4);
        $hiddenLength = max(0, $totalLength - strlen($visible));

        return str_repeat('*', $hiddenLength) . $visible;
    }

    /**
     * Blind index HMAC-SHA256 atas nilai yang sudah dinormalkan. `$purpose` memisahkan
     * domain (mis. `nik`, `npwp_16`) sehingga nilai sama di jenis PII berbeda tidak bertabrakan.
     */
    public static function blindIndex(string $normalizedValue, string $purpose): string
    {
        return hash_hmac('sha256', $purpose . ':' . $normalizedValue, (string) config('app.key'));
    }
}
