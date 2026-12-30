<?php

namespace App\Domain\Products;

use Illuminate\Support\Str;

/**
 * Hitungan kombinasi, nama, dan kode varian (#2254). Tanpa database; huruf besar/kecil dianggap sama.
 *
 * @phpstan-type VariantOptions list<array{name: string, values: list<string>}>
 */
final class ProductVariantMatrix
{
    public const MAX_OPTIONS = 3;

    public const MAX_VALUES = 20;

    public const MAX_COMBINATIONS = 100;

    /** Lebar kolom `products.name` dan `products.code`. */
    private const COLUMN_LENGTH = 255;

    private const SHORT_CODE_LENGTH = 3;

    private const NUMERIC_SHORT_CODE_LENGTH = 8;

    /**
     * Sidik satu kombinasi untuk indeks unik `products_variant_combination_unique`.
     *
     * @param  list<string>  $values
     */
    public static function key(array $values): string
    {
        return hash('sha256', (string) json_encode(array_map(self::fold(...), $values), JSON_UNESCAPED_UNICODE));
    }

    public static function fold(string $text): string
    {
        return mb_strtolower(trim($text));
    }

    /**
     * Semua kombinasi; opsi terakhir berganti paling cepat.
     *
     * @param  VariantOptions  $options
     * @return list<list<string>>
     */
    public static function combinations(array $options): array
    {
        $combinations = [[]];

        foreach ($options as $option) {
            $next = [];

            foreach ($combinations as $combination) {
                foreach ($option['values'] as $value) {
                    $next[] = [...$combination, $value];
                }
            }

            $combinations = $next;
        }

        return $combinations;
    }

    /**
     * Nama "<nama dasar> - <nilai> / <nilai>". Bila terlalu panjang, nama dasarnya yang dipotong.
     *
     * @param  list<string>  $values
     */
    public static function name(string $baseName, array $values): string
    {
        return self::fit($baseName, ' - ' . implode(' / ', $values));
    }

    /**
     * Kode "<kode asal>-<singkatan>-<singkatan>", ditambah nomor urut mulai percobaan ke-2 bila kode sudah dipakai.
     *
     * @param  VariantOptions  $options
     * @param  list<string>  $values
     */
    public static function code(string $prefix, array $options, array $values, int $attempt = 1): string
    {
        $parts = [];

        foreach ($options as $index => $option) {
            $parts[] = self::shortCodes($option['values'])[self::fold($values[$index])];
        }

        return self::fit($prefix, '-' . implode('-', $parts) . ($attempt > 1 ? "-{$attempt}" : ''));
    }

    /**
     * Singkatan tiap nilai, berbeda satu sama lain di dalam satu opsi: Hitam = HIT, XXXL = XXXL, 1000 ml = 1000ML.
     *
     * @param  list<string>  $values
     * @return array<array-key, string> dikunci nilai yang sudah dilewatkan {@see fold()}
     */
    private static function shortCodes(array $values): array
    {
        $codes = [];

        foreach ($values as $index => $value) {
            $text = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($value)));

            $short = match (true) {
                $text === '' => 'V' . ($index + 1),
                preg_match('/\d/', $text) === 1 => substr($text, 0, self::NUMERIC_SHORT_CODE_LENGTH),
                strlen($text) <= self::SHORT_CODE_LENGTH + 1 => $text,
                default => substr($text, 0, self::SHORT_CODE_LENGTH),
            };

            $unique = $short;

            for ($number = 2; in_array($unique, $codes, true); $number++) {
                $unique = $short . $number;
            }

            $codes[self::fold($value)] = $unique;
        }

        return $codes;
    }

    private static function fit(string $base, string $suffix): string
    {
        return rtrim(mb_substr($base, 0, self::COLUMN_LENGTH - mb_strlen($suffix))) . $suffix;
    }
}
