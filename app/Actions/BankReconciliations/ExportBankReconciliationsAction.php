<?php

namespace App\Actions\BankReconciliations;

use App\Actions\Concerns\ConfiguredTransactionExportAction;
use App\Exports\BankReconciliationExport;

class ExportBankReconciliationsAction extends ConfiguredTransactionExportAction
{
    /**
     * @return array<string, mixed>
     */
    protected function filterDefaults(): array
    {
        return [
            'search' => null,
            'status' => null,
            'account_id' => null,
            'fiscal_year_id' => null,
            'date_from' => null,
            'date_to' => null,
        ];
    }

    protected function filenamePrefix(): string
    {
        return 'bank_reconciliations';
    }

    protected function makeExport(array $filters): object
    {
        return new BankReconciliationExport($filters);
    }
}
