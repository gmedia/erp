<?php

namespace App\Actions\JournalEntries;

use App\Actions\Concerns\ConfiguredXlsxExportAction;
use App\Actions\Concerns\ScopesTransactionExportByBranch;
use App\Exports\JournalEntryExport;

class ExportJournalEntriesAction extends ConfiguredXlsxExportAction
{
    use ScopesTransactionExportByBranch;

    protected function filenamePrefix(): string
    {
        return 'journal_entries';
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function makeExport(array $filters): object
    {
        return new JournalEntryExport($filters);
    }
}
