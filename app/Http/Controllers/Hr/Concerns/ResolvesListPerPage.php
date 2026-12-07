<?php

namespace App\Http\Controllers\Hr\Concerns;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Parser `per_page` dan `search` untuk daftar HR/payroll (T3A-PR8, #1066).
 *
 * Hanya nilai skalar yang diterima; array/objek di query string diabaikan (bukan 500).
 * `per_page` dibatasi 1..100 dan default 15 agar kontrol "Baris per halaman" di UI tidak kosong.
 */
trait ResolvesListPerPage
{
    protected function listPerPage(Request $request, int $default = 15): int
    {
        $value = $request->query('per_page');

        if (! is_string($value) || preg_match('/\A[1-9]\d{0,2}\z/', $value) !== 1) {
            return $default;
        }

        return min((int) $value, 100);
    }

    protected function listSearchTerm(Request $request): string
    {
        $value = $request->query('search');

        return is_string($value) ? trim($value) : '';
    }

    protected function likePattern(string $term): string
    {
        return '%' . addcslashes($term, '%_\\') . '%';
    }

    /**
     * Respons paginator mentah ditambah blok `meta` agar konsumen SPA (`useCrudQuery`) membaca
     * total dan halaman yang benar. Bentuk `data` tidak berubah.
     *
     * @param  LengthAwarePaginator<int, mixed>  $paginator
     */
    protected function paginatedJson(LengthAwarePaginator $paginator): JsonResponse
    {
        return response()->json(array_merge($paginator->toArray(), [
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]));
    }
}
