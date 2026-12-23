<?php

namespace App\Http\Controllers\Tax\Concerns;

use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Filter index master pajak (grup pajak & aturan pajak): pencarian kode/nama, status aktif, dan paginasi.
 *
 * Nilai query yang tidak skalar (mis. `?search[]=foo`) diabaikan alih-alih memicu error konversi string.
 */
trait AppliesTaxMasterIndexFilters
{
    abstract protected function activeCompanyId(Request $request): int;

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected function applyTaxMasterSearchFilter(Builder $query, Request $request): Builder
    {
        $search = $request->query('search');

        if (! is_string($search) || trim($search) === '') {
            return $query;
        }

        $term = '%' . addcslashes(trim($search), '%_\\') . '%';

        return $query->where(fn ($inner) => $inner
            ->where('code', 'like', $term)
            ->orWhere('name', 'like', $term));
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected function applyTaxMasterActiveFilter(Builder $query, Request $request): Builder
    {
        if (! $request->filled('is_active') || ! is_scalar($request->query('is_active'))) {
            return $query;
        }

        return $query->where('is_active', $request->boolean('is_active'));
    }

    /**
     * `?owned=1`: hanya milik perusahaan aktif. Dipakai pilihan pajak di formulir, karena pajak perusahaan lain ditolak saat
     * disimpan.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     */
    protected function applyTaxMasterOwnedFilter(Builder $query, Request $request): void
    {
        if ($request->boolean('owned')) {
            CompanyQueryScope::apply($query, $this->activeCompanyId($request));
        }
    }

    /**
     * Paginasi 1..100 baris; default 15 bila nilai kosong, non-numerik, atau non-skalar.
     */
    protected function taxMasterPerPage(Request $request): int
    {
        $raw = $request->query('per_page');

        if (! is_scalar($raw) || ! is_numeric($raw)) {
            return 15;
        }

        return min(max((int) $raw, 1), 100);
    }
}
