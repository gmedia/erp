<?php

namespace App\Actions\CreditNotes;

use App\Actions\Concerns\ConfiguredTransactionExportAction;
use App\Actions\Concerns\ScopesTransactionExportByBranch;
use App\Exports\CreditNoteExport;

class ExportCreditNotesAction extends ConfiguredTransactionExportAction
{
    use ScopesTransactionExportByBranch;

    /**
     * @return array<string, mixed>
     */
    protected function filterDefaults(): array
    {
        return [
            'search' => null,
            'customer_id' => null,
            'customer_invoice_id' => null,
            'branch_id' => null,
            'fiscal_year_id' => null,
            'reason' => null,
            'status' => null,
            'credit_note_date_from' => null,
            'credit_note_date_to' => null,
            'grand_total_min' => null,
            'grand_total_max' => null,
            'sort_by' => 'created_at',
            'sort_direction' => 'desc',
        ];
    }

    protected function filenamePrefix(): string
    {
        return 'credit_notes';
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function makeExport(array $filters): object
    {
        return new CreditNoteExport($filters);
    }
}
