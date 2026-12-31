<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\Models\Setting;
use App\Support\Accounting\BcMath;

/**
 * Format angka laporan cetak dengan aturan yang sama seperti `formatCurrency` dan `formatChangePercentage` di layar,
 * tanpa simbol mata uang. Pengaturan regional dibaca sekali karena satu laporan memuat ribuan angka.
 */
final readonly class ReportNumberFormatter
{
    private const NOT_APPLICABLE = '—';

    public function __construct(
        private string $thousand,
        private string $decimal,
        private bool $hideDecimal,
    ) {}

    public static function fromSettings(): self
    {
        $settings = Setting::getManyCached();
        $separator = fn (string $key, string $default): string => is_string($settings[$key] ?? null) && $settings[$key] !== ''
            ? $settings[$key]
            : $default;

        return new self(
            $separator('number_format_thousand', '.'),
            $separator('number_format_decimal', ','),
            (bool) ($settings['number_format_hide_decimal'] ?? false),
        );
    }

    /**
     * Angka bulat tampil tanpa desimal, selain itu dengan dua desimal.
     */
    public function amount(mixed $value, bool $wholeNumber = false): string
    {
        $formatted = $this->format($value, $wholeNumber ? 0 : 2);

        return str_ends_with($formatted, $this->decimal . '00') ? substr($formatted, 0, -strlen($this->decimal) - 2) : $formatted;
    }

    /**
     * Tabel datar di layar menampilkan nol sebagai `-`.
     */
    public function amountOrDash(mixed $value, bool $wholeNumber = false): string
    {
        return (float) $value === 0.0 ? '-' : $this->amount($value, $wholeNumber);
    }

    public function changePercentage(mixed $percentage, mixed $comparisonBase): string
    {
        return (float) $comparisonBase === 0.0 ? self::NOT_APPLICABLE : $this->format($percentage, 1) . '%';
    }

    private function format(mixed $value, int $scale): string
    {
        $rounded = BcMath::round(BcMath::normalizeDecimalString($value) ?? '0', $this->hideDecimal ? 0 : $scale);
        [$integer, $fraction] = array_pad(explode('.', ltrim($rounded, '-'), 2), 2, '');
        $sign = str_starts_with($rounded, '-') && trim($integer . $fraction, '0') !== '' ? '-' : '';
        $firstGroup = strlen($integer) % 3;
        $groups = [
            ...($firstGroup > 0 ? [substr($integer, 0, $firstGroup)] : []),
            ...(strlen($integer) >= 3 ? str_split(substr($integer, $firstGroup), 3) : []),
        ];

        return $sign . implode($this->thousand, $groups) . ($fraction !== '' ? $this->decimal . $fraction : '');
    }
}
