<?php

namespace App\Exports;

use App\Domain\PeriodClosings\PeriodClosingFilterService;
use App\Exports\Concerns\BaseExport;
use App\Models\PeriodClosing;
use Illuminate\Database\Eloquent\Builder;

class PeriodClosingExport extends BaseExport
{
    public function query(): Builder
    {
        $query = PeriodClosing::query()->with(['fiscalYear', 'closedBy', 'reopenedBy']);

        $this->applyListFilters(
            $query,
            $this->filters,
            app(PeriodClosingFilterService::class),
            PeriodClosingFilterService::SEARCH_FIELDS,
            PeriodClosingFilterService::SORTABLE_FIELDS,
        );

        return $query;
    }

    protected function columns(): array
    {
        return [
            'ID' => fn (PeriodClosing $item): mixed => $item->id,
            'Fiscal Year' => fn (PeriodClosing $item): mixed => $this->relatedAttribute($item, 'fiscalYear', 'name'),
            'Period Month' => fn (PeriodClosing $item): mixed => $item->period_month,
            'Period Year' => fn (PeriodClosing $item): mixed => $item->period_year,
            'Closing Type' => fn (PeriodClosing $item): mixed => $item->closing_type,
            'Status' => fn (PeriodClosing $item): mixed => $item->status,
            'Net Income' => fn (PeriodClosing $item): mixed => (float) $item->net_income,
            'Closed By' => fn (PeriodClosing $item): mixed => $this->relatedAttribute($item, 'closedBy', 'name'),
            'Closed At' => fn (PeriodClosing $item): mixed => $this->formatIso8601($item->closed_at),
        ];
    }
}
