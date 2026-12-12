<?php

namespace App\Support\Portal;

/**
 * Aritmetika uang portal vendor (T5B-PR4, #1295) — murni BCMath, tanpa cast `(float)`.
 *
 * Nilai masukan dinormalisasi ke string desimal (string kosong menjadi `0`) agar aman di
 * PHP 8.4, lalu seluruh operasi memakai skala eksplisit. Pembulatan memakai half-up
 * (menjauhi nol untuk nilai negatif) supaya konsisten dengan pembulatan dokumen internal.
 */
final class PortalMoney
{
    public const SCALE = 2;

    private const WORK_SCALE = 8;

    public static function normalize(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed === '' ? '0' : $trimmed;
        }

        if (is_float($value)) {
            // Masukan JSON numerik; bukan cast untuk perhitungan, hanya serialisasi input.
            return rtrim(rtrim(sprintf('%.8F', $value), '0'), '.') ?: '0';
        }

        return '0';
    }

    public static function add(string ...$values): string
    {
        $total = '0';

        foreach ($values as $value) {
            $total = bcadd($total, self::normalize($value), self::SCALE);
        }

        return $total;
    }

    public static function sub(string $a, string $b): string
    {
        return bcsub(self::normalize($a), self::normalize($b), self::SCALE);
    }

    public static function mul(string $a, string $b): string
    {
        return bcmul(self::normalize($a), self::normalize($b), self::WORK_SCALE);
    }

    public static function div(string $a, string $b): string
    {
        $divisor = self::normalize($b);

        if (bccomp($divisor, '0', self::WORK_SCALE) === 0) {
            return '0';
        }

        return bcdiv(self::normalize($a), $divisor, self::WORK_SCALE);
    }

    /**
     * Persentase dari nominal: `amount * percent / 100`.
     */
    public static function percentOf(string $amount, string $percent): string
    {
        return self::div(self::mul($amount, $percent), '100');
    }

    public static function round(string $value, int $scale = self::SCALE): string
    {
        $value = self::normalize($value);

        if (bccomp($value, '0', self::WORK_SCALE) === 0) {
            return bcadd('0', '0', $scale);
        }

        $half = '0.' . str_repeat('0', $scale) . '5';
        $adjusted = bccomp($value, '0', self::WORK_SCALE) === -1
            ? bcsub($value, $half, $scale + 1)
            : bcadd($value, $half, $scale + 1);

        return bcadd($adjusted, '0', $scale);
    }

    public static function compare(string $a, string $b): int
    {
        return bccomp(self::normalize($a), self::normalize($b), self::SCALE);
    }

    public static function isPositive(string $value): bool
    {
        return bccomp(self::normalize($value), '0', self::SCALE) === 1;
    }

    public static function maxZero(string $value): string
    {
        return self::compare($value, '0') === -1 ? '0.00' : self::round($value);
    }
}
