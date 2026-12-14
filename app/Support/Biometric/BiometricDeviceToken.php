<?php

namespace App\Support\Biometric;

use Illuminate\Support\Str;

/**
 * Token bearer perangkat biometrik (T6D-PR7, #1397). Token acak dibuat server; yang disimpan hanya SHA-256-nya.
 * Verifikasi memakai perbandingan konstan-waktu (`hash_equals`).
 */
final class BiometricDeviceToken
{
    private const LENGTH = 48;

    public static function generate(): string
    {
        return Str::random(self::LENGTH);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function matches(string $token, string $storedHash): bool
    {
        return $token !== '' && hash_equals($storedHash, self::hash($token));
    }
}
