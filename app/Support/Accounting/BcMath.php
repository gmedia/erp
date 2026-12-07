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

        return bccomp($value, '0', $scale + 2) < 0
            ? bcsub($value, $half, $scale)
            : bcadd($value, $half, $scale);
    }
}
