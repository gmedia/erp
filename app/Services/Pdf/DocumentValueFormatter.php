<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\Models\Setting;
use App\Support\Accounting\BcMath;
use Carbon\CarbonInterface;

/**
 * Format angka dan tanggal dokumen cetak mengikuti Pengaturan regional perusahaan, sama seperti di layar.
 * Semua hitungan memakai string desimal (tanpa float) agar nominal besar tidak bergeser.
 */
final class DocumentValueFormatter
{
    private const MONEY_SCALE = 2;

    /**
     * Desimal hanya disembunyikan bila memang nol: sen pada dokumen tagihan tidak pernah hilang diam-diam.
     */
    public function money(mixed $amount): string
    {
        $value = BcMath::round(BcMath::normalizeDecimalString($amount) ?? '0', self::MONEY_SCALE);
        $fraction = substr($value, -self::MONEY_SCALE);
        $hidesFraction = $fraction === '00' && (bool) $this->setting('number_format_hide_decimal');

        return $this->number(substr($value, 0, -self::MONEY_SCALE - 1), $hidesFraction ? '' : $fraction);
    }

    /**
     * Kuantitas tanpa nol di belakang koma: `2.00` menjadi `2`, `2.50` menjadi `2,5`.
     */
    public function quantity(mixed $quantity): string
    {
        [$integer, $fraction] = array_pad(explode('.', BcMath::normalizeDecimalString($quantity) ?? '0', 2), 2, '');

        return $this->number($integer, rtrim($fraction, '0'));
    }

    /**
     * Persen, atau `-` bila nol.
     */
    public function percent(mixed $percent): string
    {
        $formatted = $this->quantity($percent);

        return $formatted === '0' ? '-' : $formatted . '%';
    }

    public function date(?CarbonInterface $date): string
    {
        if ($date === null) {
            return '-';
        }

        $pattern = trim((string) $this->setting('date_format'));

        return $date->locale(app()->getLocale())->translatedFormat($pattern !== '' ? $pattern : 'd/m/Y');
    }

    private function number(string $integer, string $fraction): string
    {
        $sign = str_starts_with($integer, '-') ? '-' : '';
        $digits = ltrim($integer, '-');
        $width = intdiv(strlen($digits) + 2, 3) * 3;
        $groups = str_split(str_pad($digits, $width, ' ', STR_PAD_LEFT), 3);

        return $sign
            . ltrim(implode($this->separator('number_format_thousand', '.'), $groups))
            . ($fraction !== '' ? $this->separator('number_format_decimal', ',') . $fraction : '');
    }

    private function separator(string $key, string $default): string
    {
        $value = $this->setting($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private function setting(string $key): mixed
    {
        return Setting::getManyCached()[$key] ?? null;
    }
}
