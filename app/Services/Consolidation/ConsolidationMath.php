<?php

namespace App\Services\Consolidation;

/**
 * Aritmetika desimal murni BCMath untuk konsolidasi (T4D-PR5, #1098). Tanpa cast float.
 * Pembulatan setengah ke atas (menjauhi nol) pada skala uang 2 desimal.
 */
final class ConsolidationMath
{
    public const MONEY_SCALE = 2;

    public const RATE_SCALE = 6;

    private const WORK_SCALE = 12;

    public static function round(string $value, int $scale = self::MONEY_SCALE): string
    {
        $half = '0.' . str_repeat('0', $scale) . '5';
        $adjusted = bccomp($value, '0', self::WORK_SCALE) < 0
            ? bcsub($value, $half, self::WORK_SCALE)
            : bcadd($value, $half, self::WORK_SCALE);

        return self::normalize(bcadd($adjusted, '0', $scale), $scale);
    }

    public static function add(string $left, string $right): string
    {
        return self::normalize(bcadd($left, $right, self::MONEY_SCALE), self::MONEY_SCALE);
    }

    public static function sub(string $left, string $right): string
    {
        return self::normalize(bcsub($left, $right, self::MONEY_SCALE), self::MONEY_SCALE);
    }

    /**
     * Kalikan lalu bulatkan ke skala uang.
     */
    public static function mul(string $amount, string $factor): string
    {
        return self::round(bcmul($amount, $factor, self::WORK_SCALE));
    }

    public static function negate(string $value): string
    {
        return self::sub('0.00', $value);
    }

    public static function abs(string $value): string
    {
        return bccomp($value, '0', self::MONEY_SCALE) < 0 ? self::negate($value) : self::normalize(bcadd($value, '0', self::MONEY_SCALE), self::MONEY_SCALE);
    }

    public static function min(string $left, string $right): string
    {
        return bccomp($left, $right, self::MONEY_SCALE) <= 0 ? $left : $right;
    }

    public static function isZero(string $value): bool
    {
        return bccomp($value, '0', self::MONEY_SCALE) === 0;
    }

    public static function isPositive(string $value): bool
    {
        return bccomp($value, '0', self::MONEY_SCALE) > 0;
    }

    private static function normalize(string $value, int $scale): string
    {
        return $value === '-' . number_format(0, $scale, '.', '') ? number_format(0, $scale, '.', '') : $value;
    }
}
