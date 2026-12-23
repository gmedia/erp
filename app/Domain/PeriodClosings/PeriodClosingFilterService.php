<?php

namespace App\Domain\PeriodClosings;

use App\Domain\Concerns\BaseFilterService;
use Illuminate\Database\Eloquent\Builder;

class PeriodClosingFilterService
{
    use BaseFilterService;

    /** Dipakai bersama oleh daftar dan ekspor. */
    public const SEARCH_FIELDS = ['notes'];

    /** Dipakai bersama oleh daftar dan ekspor. */
    public const SORTABLE_FIELDS = [
        'period_year',
        'period_month',
        'closing_type',
        'status',
        'net_income',
        'fiscal_year_id',
        'closed_at',
        'created_at',
    ];

    public function applyAdvancedFilters(Builder $query, array $filters): void
    {
        $this->applyConfiguredFilters($query, $filters, [
            'status' => 'status',
            'closing_type' => 'closing_type',
            'fiscal_year_id' => 'fiscal_year_id',
            'period_year' => 'period_year',
            'period_month' => 'period_month',
        ]);
    }
}
