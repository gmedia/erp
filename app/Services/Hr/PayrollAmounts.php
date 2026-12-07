<?php

namespace App\Services\Hr;

/**
 * Helper aritmetika uang payroll (T3A-PR5a, #1055). Seluruhnya BCMath, tanpa `(float)`.
 *
 * Rumus dasar pajak dipusatkan di sini agar kalkulasi bulan berjalan, YTD Desember, dan rekonstruksi
 * item run sebelumnya selalu konsisten.
 */
final class PayrollAmounts
{
    public const SCALE = 2;

    public static function money(string $value): string
    {
        return bcadd($value, '0', self::SCALE);
    }

    public static function add(string ...$values): string
    {
        $total = '0';

        foreach ($values as $value) {
            $total = bcadd($total, $value, self::SCALE);
        }

        return $total;
    }

    public static function sub(string $a, string $b): string
    {
        return bcsub($a, $b, self::SCALE);
    }

    public static function maxZero(string $value): string
    {
        return bccomp($value, '0', self::SCALE) === -1 ? '0.00' : self::money($value);
    }

    public static function isPositive(string $value): bool
    {
        return bccomp($value, '0', self::SCALE) === 1;
    }

    /**
     * Penghasilan bruto kena pajak bulan berjalan: bruto tunai dikurangi tunjangan non-pajak,
     * ditambah premi pemberi kerja yang menjadi objek pajak (JKK, JKM, JKN).
     *
     * `gross_income` sudah memuat `gross_up_allowance`. Tunjangan gross-up dikeluarkan (dasar TER sebelum
     * gross-up) kecuali `$includeGrossUp` bernilai true (akumulasi YTD Pasal 17).
     *
     * @param  array<string, mixed>  $item  atribut item (string desimal)
     */
    public static function taxableGross(array $item, bool $includeGrossUp = false): string
    {
        $cash = self::sub((string) $item['gross_income'], (string) $item['non_taxable_allowances']);

        if (! $includeGrossUp) {
            $cash = self::sub($cash, (string) $item['gross_up_allowance']);
        }

        return self::add(
            self::maxZero($cash),
            (string) $item['bpjs_jkk_employer'],
            (string) $item['bpjs_jkm_employer'],
            (string) $item['bpjs_jkn_employer'],
        );
    }

    /**
     * Iuran karyawan JHT + JP: pengurang penghasilan tahunan (JKN karyawan BUKAN pengurang).
     *
     * @param  array<string, mixed>  $item
     */
    public static function employeeJhtJp(array $item): string
    {
        return self::add((string) $item['bpjs_jht_employee'], (string) $item['bpjs_jp_employee']);
    }
}
