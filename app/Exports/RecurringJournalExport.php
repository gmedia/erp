<?php

namespace App\Exports;

use App\Domain\RecurringJournals\RecurringJournalFilterService;
use App\Exports\Concerns\BaseExport;
use App\Models\RecurringJournal;
use Illuminate\Database\Eloquent\Builder;

class RecurringJournalExport extends BaseExport
{
    public function query(): Builder
    {
        $query = RecurringJournal::query()->with(['fiscalYear', 'creator', 'lines']);

        $this->applyListFilters(
            $query,
            $this->filters,
            app(RecurringJournalFilterService::class),
            RecurringJournalFilterService::SEARCH_FIELDS,
            RecurringJournalFilterService::SORTABLE_FIELDS,
        );

        return $query;
    }

    protected function columns(): array
    {
        return [
            'ID' => fn (RecurringJournal $item): mixed => $item->id,
            'Name' => fn (RecurringJournal $item): mixed => $item->name,
            'Frequency' => fn (RecurringJournal $item): mixed => $item->frequency,
            'Next Run Date' => fn (RecurringJournal $item): mixed => $this->formatDateValue(
                $item->next_run_date,
                'Y-m-d',
            ),
            'Last Run Date' => fn (RecurringJournal $item): mixed => $this->formatDateValue(
                $item->last_run_date,
                'Y-m-d',
            ),
            'Total Amount' => fn (RecurringJournal $item): mixed => (float) $item->total_amount,
            'Auto Post' => fn (RecurringJournal $item): mixed => $item->auto_post ? 'Yes' : 'No',
            'Active' => fn (RecurringJournal $item): mixed => $item->is_active ? 'Yes' : 'No',
            'Fiscal Year' => fn (RecurringJournal $item): mixed => $this->relatedAttribute($item, 'fiscalYear', 'name'),
            'Created By' => fn (RecurringJournal $item): mixed => $this->relatedAttribute($item, 'creator', 'name'),
        ];
    }
}
