<?php

namespace App\Actions\CustomerInvoices;

use App\Actions\Concerns\ConfiguredTransactionExportAction;
use App\Actions\Concerns\ScopesTransactionExportByBranch;
use App\Exports\CustomerInvoiceExport;

class ExportCustomerInvoicesAction extends ConfiguredTransactionExportAction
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
            'branch_id' => null,
            'fiscal_year_id' => null,
            'status' => null,
            'currency' => null,
            'invoice_date_from' => null,
            'invoice_date_to' => null,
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
        return 'customer_invoices';
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function makeExport(array $filters): object
    {
        return new CustomerInvoiceExport($filters);
    }
}
