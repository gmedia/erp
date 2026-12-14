<?php

namespace App\Services\CustomFields;

use App\Exceptions\ApiErrorException;

/**
 * Konstanta bersama impor/ekspor field kustom (T6A-PR7, #1419).
 *
 * - Batas baris dihitung SEBELUM pemrosesan agar satu berkas tidak memaksa beban tak terbatas.
 * - Kolom ekspor/impor ditetapkan di sini agar kedua arah tidak saling menyimpang.
 */
final class CustomFieldSpreadsheet
{
    /** Jumlah baris data maksimum per berkas impor. */
    public const MAX_ROWS = 2000;

    /** Batas baris ekspor (mencegah ekspor tak terbatas). */
    public const MAX_EXPORT_ROWS = 20000;

    /**
     * @var list<string>
     */
    public const DEFINITION_COLUMNS = [
        'entity',
        'code',
        'label',
        'type',
        'options',
        'validation',
        'required',
        'is_active',
        'sort_order',
    ];

    /**
     * @var list<string>
     */
    public const VALUE_COLUMNS = [
        'entity',
        'entity_id',
        'code',
        'value',
    ];

    /**
     * Tolak 422 bila berkas melewati `MAX_ROWS` baris data (sebelum baris apa pun diproses).
     *
     * @throws ApiErrorException
     */
    public static function assertWithinRowLimit(int $dataRows): void
    {
        if ($dataRows > self::MAX_ROWS) {
            throw ApiErrorException::translated(422, 'custom_field.import_too_many_rows', 'custom_fields.import_too_many_rows', ['max' => self::MAX_ROWS]);
        }
    }

    /**
     * Ubah sel bernilai boolean/ya-tidak/1-0 menjadi bool. Nilai tak dikenal -> null (ditolak validasi).
     */
    public static function toBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $text = strtolower(trim((string) $value));

        return match ($text) {
            '1', 'true', 'ya', 'yes', 'y' => true,
            '0', 'false', 'tidak', 'no', 'n' => false,
            default => null,
        };
    }

    /**
     * Sel nilai dari spreadsheet dinormalisasi ke bentuk yang diterima `CustomFieldValueService`.
     *
     * Spreadsheet/CSV membaca angka sebagai float (mis. `1250.50` -> `1250.5`). Layanan menolak float demi
     * presisi, jadi float dikembalikan ke string desimal dengan representasi terpendek yang masih identik
     * (`1250.5`), tanpa menambah digit. Teks lain dibiarkan apa adanya agar layanan yang memutuskan.
     */
    public static function value(mixed $raw): mixed
    {
        if (! is_float($raw)) {
            return $raw;
        }

        // `serialize_precision=-1` menghasilkan digit terpendek yang round-trip (tanpa 0.30000000000000004).
        $text = rtrim(rtrim(sprintf('%.15F', $raw), '0'), '.');

        return $text === '' || $text === '-0' ? '0' : $text;
    }

    /**
     * Sel kosong/null -> null; selain itu string bersih.
     */
    public static function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
