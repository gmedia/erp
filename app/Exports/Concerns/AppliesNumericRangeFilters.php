<?php

namespace App\Exports\Concerns;

use Illuminate\Database\Eloquent\Builder;

trait AppliesNumericRangeFilters
{
    /**
     * Batas 0 ikut menyaring (mis. `amount_due_max=0` untuk dokumen lunas), jadi jangan diuji dengan empty().
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, array{min: string, max: string}>  $map
     */
    protected function applyNumericRangeFilters(Builder $query, array $filters, array $map): void
    {
        foreach ($map as $column => $rangeKeys) {
            if (filled($filters[$rangeKeys['min']] ?? null)) {
                $query->where($column, '>=', $filters[$rangeKeys['min']]);
            }

            if (filled($filters[$rangeKeys['max']] ?? null)) {
                $query->where($column, '<=', $filters[$rangeKeys['max']]);
            }
        }
    }
}
