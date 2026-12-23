<?php

namespace App\Domain\RecurringJournals;

use App\Domain\Concerns\BaseFilterService;
use Illuminate\Database\Eloquent\Builder;

class RecurringJournalFilterService
{
    use BaseFilterService;

    /** Dipakai bersama oleh daftar dan ekspor. */
    public const SEARCH_FIELDS = ['name', 'description'];

    /** Dipakai bersama oleh daftar dan ekspor. */
    public const SORTABLE_FIELDS = [
        'name',
        'frequency',
        'next_run_date',
        'last_run_date',
        'total_amount',
        'is_active',
        'auto_post',
        'created_at',
    ];

    public function applyAdvancedFilters(Builder $query, array $filters): void
    {
        $this->applyConfiguredFilters(
            $query,
            $filters,
            [
                'frequency' => 'frequency',
                'fiscal_year_id' => 'fiscal_year_id',
            ],
            [
                'next_run_date' => ['from' => 'next_run_from', 'to' => 'next_run_to'],
            ],
        );

        $this->applyBooleanFilter($query, $filters, 'is_active');
    }
}
