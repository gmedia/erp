<?php

namespace App\Support\Treasury;

use Illuminate\Http\Request;

/**
 * Filter daftar bersama untuk uang muka dan klaim beban (T3B-PR4b, #1062).
 *
 * Semua masukan diperlakukan sebagai string skalar; array/nested-array diabaikan (tidak pernah HTTP 500).
 */
final class TreasuryListFilters
{
    /**
     * Kata kunci pencarian yang sudah dipangkas ('' bila kosong atau bukan string).
     */
    public static function search(Request $request): string
    {
        $search = $request->input('search');

        return is_string($search) ? trim($search) : '';
    }

    /**
     * Pola LIKE dengan karakter wildcard (%, _, \) di-escape agar pencarian harfiah.
     */
    public static function likeTerm(string $search): string
    {
        return '%' . addcslashes($search, '%_\\') . '%';
    }

    /**
     * Status dipisah koma (mis. `disbursed,partially_settled`); entri kosong dibuang.
     *
     * @return list<string>
     */
    public static function statuses(Request $request): array
    {
        $status = $request->input('status');

        if (! is_string($status)) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $status)),
            fn (string $value): bool => $value !== '',
        ));
    }

    /**
     * ID numerik positif dari kunci masukan, atau null bila tidak valid.
     */
    public static function positiveId(Request $request, string $key): ?int
    {
        $value = $request->input($key);

        if (! is_string($value) || ! ctype_digit($value) || (int) $value < 1) {
            return null;
        }

        return (int) $value;
    }
}
