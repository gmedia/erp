<?php

namespace App\Actions\RecurringJournals;

use App\Actions\Concerns\InteractsWithIndexRequest;
use App\Domain\RecurringJournals\RecurringJournalFilterService;
use App\Http\Requests\RecurringJournals\IndexRecurringJournalRequest;
use App\Models\RecurringJournal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class IndexRecurringJournalsAction
{
    use InteractsWithIndexRequest;

    public function __construct(
        private RecurringJournalFilterService $filterService,
    ) {}

    public function execute(IndexRecurringJournalRequest $request, ?int $companyId = null): LengthAwarePaginator
    {
        $query = RecurringJournal::query()->with(['fiscalYear', 'creator', 'lines.account']);
        $this->scopeToCompany($query, $companyId);

        return $this->handleIndexRequest(
            $request,
            $query,
            $this->filterService,
            RecurringJournalFilterService::SEARCH_FIELDS,
            ['frequency', 'is_active', 'fiscal_year_id', 'next_run_from', 'next_run_to'],
            'created_at',
            RecurringJournalFilterService::SORTABLE_FIELDS,
        );
    }
}
