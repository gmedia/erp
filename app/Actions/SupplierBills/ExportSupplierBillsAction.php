<?php

namespace App\Actions\SupplierBills;

use App\Actions\Concerns\ConfiguredTransactionExportAction;
use App\Actions\Concerns\ScopesTransactionExportByBranch;
use App\Exports\SupplierBillExport;

class ExportSupplierBillsAction extends ConfiguredTransactionExportAction
{
    use ScopesTransactionExportByBranch;

    /**
     * @return array<string, mixed>
     */
    protected function filterDefaults(): array
    {
        return [
            'search' => null,
            'supplier_id' => null,
            'branch_id' => null,
            'fiscal_year_id' => null,
            'status' => null,
            'currency' => null,
            'bill_date_from' => null,
            'bill_date_to' => null,
            'due_date_from' => null,
            'due_date_to' => null,
            'grand_total_min' => null,
            'grand_total_max' => null,
            'amount_due_min' => null,
            'amount_due_max' => null,
            'sort_by' => 'created_at',
            'sort_direction' => 'desc',
        ];
    }

    protected function filenamePrefix(): string
    {
        return 'supplier_bills';
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function makeExport(array $filters): object
    {
        return new SupplierBillExport($filters);
    }
}
