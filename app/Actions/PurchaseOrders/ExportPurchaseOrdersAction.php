<?php

namespace App\Actions\PurchaseOrders;

use App\Actions\Concerns\ConfiguredTransactionExportAction;
use App\Actions\Concerns\ForcesBranchOnExport;
use App\Exports\PurchaseOrderExport;
use Illuminate\Support\Str;

class ExportPurchaseOrdersAction extends ConfiguredTransactionExportAction
{
    use ForcesBranchOnExport;

    /**
     * @return array<string, mixed>
     */
    protected function filterDefaults(): array
    {
        return [
            'search' => null,
            'supplier_id' => null,
            'warehouse_id' => null,
            'status' => null,
            'currency' => null,
            'order_date_from' => null,
            'order_date_to' => null,
            'expected_delivery_date_from' => null,
            'expected_delivery_date_to' => null,
            'grand_total_min' => null,
            'grand_total_max' => null,
            'sort_by' => 'created_at',
            'sort_direction' => 'desc',
        ];
    }

    protected function filenamePrefix(): string
    {
        return 'purchase_orders';
    }

    protected function exportFilename(): string
    {
        return $this->filenamePrefix() . '_export_' . now()->format('Y-m-d_H-i-s') . '_' . Str::ulid() . '.xlsx';
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function makeExport(array $filters): object
    {
        return new PurchaseOrderExport($filters);
    }
}
