<?php

namespace App\Actions\ArReceipts;

use App\Actions\Concerns\ConfiguredTransactionExportAction;
use App\Actions\Concerns\ScopesTransactionExportByBranch;
use App\Exports\ArReceiptExport;

class ExportArReceiptsAction extends ConfiguredTransactionExportAction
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
            'bank_account_id' => null,
            'status' => null,
            'payment_method' => null,
            'currency' => null,
            'receipt_date_from' => null,
            'receipt_date_to' => null,
            'total_amount_min' => null,
            'total_amount_max' => null,
            'sort_by' => 'created_at',
            'sort_direction' => 'desc',
        ];
    }

    protected function filenamePrefix(): string
    {
        return 'ar_receipts';
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function makeExport(array $filters): object
    {
        return new ArReceiptExport($filters);
    }
}
