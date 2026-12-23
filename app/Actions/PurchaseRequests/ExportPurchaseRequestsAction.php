<?php

namespace App\Actions\PurchaseRequests;

use App\Actions\Concerns\ConfiguredTransactionExportAction;
use App\Actions\Concerns\ScopesTransactionExportByBranch;
use App\Exports\PurchaseRequestExport;

class ExportPurchaseRequestsAction extends ConfiguredTransactionExportAction
{
    use ScopesTransactionExportByBranch;

    /**
     * @return array<string, mixed>
     */
    protected function filterDefaults(): array
    {
        return [
            'search' => null,
            'branch_id' => null,
            'department_id' => null,
            'requested_by' => null,
            'priority' => null,
            'status' => null,
            'request_date_from' => null,
            'request_date_to' => null,
            'required_date_from' => null,
            'required_date_to' => null,
            'estimated_amount_min' => null,
            'estimated_amount_max' => null,
            'sort_by' => 'created_at',
            'sort_direction' => 'desc',
        ];
    }

    protected function filenamePrefix(): string
    {
        return 'purchase_requests';
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function makeExport(array $filters): object
    {
        return new PurchaseRequestExport($filters);
    }
}
