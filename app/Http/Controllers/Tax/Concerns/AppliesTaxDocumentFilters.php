<?php

namespace App\Http\Controllers\Tax\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Filter query bersama dokumen pajak (Faktur Pajak & Bukti Potong PPh).
 *
 * Parameter masa pajak hanya diterima bila skalar (string/numeric): `?tax_period_year[]=2026`
 * diabaikan alih-alih menyebabkan error konversi.
 */
trait AppliesTaxDocumentFilters
{
    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected function applyTaxPeriodFilters(Builder $query, Request $request): Builder
    {
        return $query
            ->when($this->scalarQueryValue($request, 'tax_period_year'), fn ($q, $v) => $q->where('tax_period_year', (int) $v))
            ->when($this->scalarQueryValue($request, 'tax_period_month'), fn ($q, $v) => $q->where('tax_period_month', (int) $v));
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected function applyTaxSearchFilter(Builder $query, Request $request, string $numberColumn, string $nameColumn): Builder
    {
        $search = $request->query('search');

        if (! is_string($search) || $search === '') {
            return $query;
        }

        $term = '%' . addcslashes($search, '%_\\') . '%';

        return $query->where(fn ($inner) => $inner
            ->where($numberColumn, 'like', $term)
            ->orWhere($nameColumn, 'like', $term));
    }

    /**
     * Nilai query string skalar atau null; array (mis. `?k[]=1`) diabaikan.
     */
    private function scalarQueryValue(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : null;
    }
}
