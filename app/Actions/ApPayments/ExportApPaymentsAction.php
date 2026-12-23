<?php

namespace App\Actions\ApPayments;

use App\Actions\Concerns\ConfiguredTransactionExportAction;
use App\Actions\Concerns\ScopesTransactionExportByBranch;
use App\Exports\ApPaymentExport;

class ExportApPaymentsAction extends ConfiguredTransactionExportAction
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
            'bank_account_id' => null,
            'status' => null,
            'payment_method' => null,
            'currency' => null,
            'payment_date_from' => null,
            'payment_date_to' => null,
            'total_amount_min' => null,
            'total_amount_max' => null,
            'sort_by' => 'created_at',
            'sort_direction' => 'desc',
        ];
    }

    protected function filenamePrefix(): string
    {
        return 'ap_payments';
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function makeExport(array $filters): object
    {
        return new ApPaymentExport($filters);
    }
}
