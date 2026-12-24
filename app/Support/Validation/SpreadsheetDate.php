<?php

namespace App\Support\Validation;

use Closure;
use Illuminate\Support\Facades\Validator;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Tanggal dari sel impor Excel (#2031).
 *
 * Sel tanggal asli terbaca sebagai nomor seri (46037 = 2026-01-15), sedangkan sel teks terbaca apa adanya. Panggil
 * `normalize()` dulu, lalu validasi hasilnya dengan `rule()`. Aturan `date` bawaan saja tidak cukup: angka 20260115
 * lolos, lalu Eloquent menyimpannya sebagai detik sejak 1970.
 */
final class SpreadsheetDate
{
    /**
     * Nomor seri 1954-10-03 s.d. 2119-01-11. Angka di luar rentang ini hampir pasti bukan sel tanggal, mis. tahun 2026.
     */
    private const MIN_SERIAL = 20000;
    private const MAX_SERIAL = 80000;

    /**
     * Mengubah nomor seri menjadi `Y-m-d` (jam dibuang). Nilai lain dikembalikan apa adanya.
     */
    public static function normalize(mixed $value): mixed
    {
        if (! is_numeric($value) || $value < self::MIN_SERIAL || $value > self::MAX_SERIAL) {
            return $value;
        }

        return ExcelDate::excelToDateTimeObject((int) $value)->format('Y-m-d');
    }

    public static function rule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_numeric($value) || Validator::make(['date' => $value], ['date' => 'date'])->fails()) {
                $fail('assets.import_invalid_date')->translate(['column' => $attribute, 'value' => $value]);
            }
        };
    }
}
