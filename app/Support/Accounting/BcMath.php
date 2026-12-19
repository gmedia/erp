<?php

namespace App\Support\Accounting;

/**
 * Pembulatan desimal half-away-from-zero berbasis BCMath (tanpa float) untuk nilai uang/kuantitas.
 * `bcround()` bawaan baru ada di PHP 8.4, sedangkan proyek mendukung PHP 8.2+.
 */
final class BcMath
{
    public static function round(string $value, int $scale): string
    {
        $half = '0.' . str_repeat('0', $scale) . '5';

        return str_starts_with(ltrim($value), '-')
            ? bcsub($value, $half, $scale)
            : bcadd($value, $half, $scale);
    }

    /**
     * Normalisasi angka (int/float/string desimal, termasuk notasi ilmiah) ke string desimal polos
     * yang aman untuk BCMath tanpa cast float. Mengembalikan null bila nilai tidak valid.
     */
    public static function normalizeDecimalString(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                return null;
            }

            $formatted = rtrim(rtrim(sprintf('%.12F', $value), '0'), '.');

            return $formatted === '' || $formatted === '-0' ? '0' : $formatted;
        }

        if (! is_string($value)) {
            return null;
        }

        $text = trim($value);

        if (preg_match('/\A([+-]?)(?:(\d+)(?:\.(\d*))?|\.(\d+))(?:[eE]([+-]?\d+))?\z/', $text, $matches) !== 1) {
            return null;
        }

        $negative = $matches[1] === '-';
        $integerPart = $matches[2] ?? '';
        $fractionPart = $matches[3] ?? '';

        if ($integerPart === '' && ($matches[4] ?? '') !== '') {
            $fractionPart = $matches[4];
        }

        $exponent = isset($matches[5]) && $matches[5] !== '' ? (int) $matches[5] : 0;
        $digits = $integerPart . $fractionPart;

        if ($digits === '' || strlen($digits) > 100 || abs($exponent) > 30) {
            return null;
        }

        $point = strlen($integerPart) + $exponent;
        $trimmedDigits = ltrim($digits, '0');
        $point -= strlen($digits) - strlen($trimmedDigits);
        $digits = $trimmedDigits;

        if ($digits === '') {
            return '0';
        }

        if ($point <= 0) {
            $plain = '0.' . str_repeat('0', -$point) . $digits;
        } elseif ($point >= strlen($digits)) {
            $plain = $digits . str_repeat('0', $point - strlen($digits));
        } else {
            $plain = substr($digits, 0, $point) . '.' . substr($digits, $point);
        }

        return ($negative ? '-' : '') . $plain;
    }
}
