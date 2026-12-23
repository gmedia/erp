<?php

namespace App\Actions\RecurringJournals;

use App\Actions\Concerns\ConfiguredTransactionExportAction;
use App\Exports\RecurringJournalExport;

class ExportRecurringJournalsAction extends ConfiguredTransactionExportAction
{
    /**
     * @return array<string, mixed>
     */
    protected function filterDefaults(): array
    {
        return [
            'search' => null,
            'frequency' => null,
            'is_active' => null,
            'fiscal_year_id' => null,
            'next_run_from' => null,
            'next_run_to' => null,
            'sort_by' => 'created_at',
            'sort_direction' => 'desc',
        ];
    }

    protected function filenamePrefix(): string
    {
        return 'recurring_journals';
    }

    protected function makeExport(array $filters): object
    {
        return new RecurringJournalExport($filters);
    }
}
