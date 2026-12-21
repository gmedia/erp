<?php

namespace App\Health;

/**
 * Pertahanan kedua: menyaring pesan dan metadata sebelum dikirim ke klien atau notifikasi.
 * Menghapus IP, host:port, URL, dan kata yang menyerupai kredensial dari teks bebas.
 * Kunci metadata yang sensitif dibuang seluruhnya.
 */
final class SystemHealthSanitizer
{
    /** @var list<string> */
    private const SENSITIVE_META_KEYS = [
        'password', 'secret', 'token', 'key', 'dsn', 'endpoint', 'host', 'url', 'user', 'username', 'credential',
    ];

    private const IPV6_PATTERN = '/(?<![0-9a-fA-F:])'
        . '(?:(?:[0-9a-fA-F]{1,4}:){7}[0-9a-fA-F]{1,4}'
        . '|(?:[0-9a-fA-F]{1,4}:){1,7}:'
        . '|(?:[0-9a-fA-F]{1,4}:){1,6}:[0-9a-fA-F]{1,4}'
        . '|(?:[0-9a-fA-F]{1,4}:){1,5}(?::[0-9a-fA-F]{1,4}){1,2}'
        . '|(?:[0-9a-fA-F]{1,4}:){1,4}(?::[0-9a-fA-F]{1,4}){1,3}'
        . '|(?:[0-9a-fA-F]{1,4}:){1,3}(?::[0-9a-fA-F]{1,4}){1,4}'
        . '|(?:[0-9a-fA-F]{1,4}:){1,2}(?::[0-9a-fA-F]{1,4}){1,5}'
        . '|[0-9a-fA-F]{1,4}:(?::[0-9a-fA-F]{1,4}){1,6}'
        . '|:(?:(?::[0-9a-fA-F]{1,4}){1,7}|:))'
        . '(?![0-9a-fA-F:])/';

    public static function message(?string $message): string
    {
        if ($message === null || $message === '') {
            return '';
        }

        $clean = preg_replace('#[a-z][a-z0-9+.\-]*://[^\s`\'"]+#i', '[url disembunyikan]', $message) ?? $message;
        $clean = preg_replace('/\b\d{1,3}(?:\.\d{1,3}){3}(?::\d+)?\b/', '[alamat disembunyikan]', $clean) ?? $clean;
        $credentialPattern = '/\b(?:password|passwd|pwd|secret|token|api[_-]?key)\s*[=:]\s*\S+/i';
        $clean = preg_replace($credentialPattern, '[kredensial disembunyikan]', $clean) ?? $clean;

        return $clean;
    }

    /**
     * Sanitasi teks notifikasi webhook: gabungan sanitizer pesan standar, redaksi kredensial
     * huruf besar, path berkas, alamat IPv6, dan batas panjang.
     */
    public static function alertText(?string $message, int $maxLength = 500): string
    {
        $clean = self::message($message);

        if ($clean === '') {
            return '';
        }

        $clean = preg_replace('/\b[A-Z][A-Z0-9_]{2,}\s*=\s*\S+/', '[kredensial disembunyikan]', $clean) ?? $clean;
        $clean = preg_replace('#(?:\b[A-Za-z]:\\\\|/)[^\s,;]+#', '[path disembunyikan]', $clean) ?? $clean;
        $clean = preg_replace(self::IPV6_PATTERN, '[alamat disembunyikan]', $clean) ?? $clean;
        $clean = preg_replace('/\s+/', ' ', trim($clean)) ?? trim($clean);

        if ($maxLength > 0 && mb_strlen($clean) > $maxLength) {
            $suffix = $maxLength > 3 ? '...' : '';
            $limit = max(0, $maxLength - strlen($suffix));
            $clean = rtrim(mb_substr($clean, 0, $limit)) . $suffix;
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public static function meta(array $meta): array
    {
        $clean = [];

        foreach ($meta as $key => $value) {
            if (self::isSensitiveKey((string) $key)) {
                continue;
            }

            $clean[$key] = is_string($value) ? self::message($value) : $value;
        }

        return $clean;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower($key);

        foreach (self::SENSITIVE_META_KEYS as $fragment) {
            if (str_contains($normalized, $fragment)) {
                return true;
            }
        }

        return false;
    }
}
