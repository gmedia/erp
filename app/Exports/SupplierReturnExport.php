<?php

namespace App\Exports;

use App\Domain\SupplierReturns\SupplierReturnFilterService;
use App\Exports\Concerns\BaseExport;
use App\Models\SupplierReturn;
use Illuminate\Database\Eloquent\Builder;

class SupplierReturnExport extends BaseExport
{
    public function query(): Builder
    {
        $query = SupplierReturn::query()->with(['purchaseOrder', 'goodsReceipt', 'supplier', 'warehouse']);

        $this->applyTransactionListFilters($query, $this->filters, app(SupplierReturnFilterService::class), 'supplier_returns');

        return $query;
    }

    protected function columns(): array
    {
        return [
            'ID' => fn (SupplierReturn $sr): mixed => $sr->id,
            'Return Number' => fn (SupplierReturn $sr): mixed => $sr->return_number,
            'PO Number' => fn (SupplierReturn $sr): mixed => $this->relatedAttribute($sr, 'purchaseOrder', 'po_number'),
            'GR Number' => fn (SupplierReturn $sr): mixed => $this->relatedAttribute($sr, 'goodsReceipt', 'gr_number'),
            'Supplier' => fn (SupplierReturn $sr): mixed => $this->relatedAttribute($sr, 'supplier', 'name'),
            'Warehouse' => fn (SupplierReturn $sr): mixed => $this->relatedAttribute($sr, 'warehouse', 'name'),
            'Return Date' => fn (SupplierReturn $sr): mixed => $this->formatDateValue($sr->return_date, 'Y-m-d'),
            'Reason' => fn (SupplierReturn $sr): mixed => $sr->reason,
            'Status' => fn (SupplierReturn $sr): mixed => $sr->status,
            'Notes' => fn (SupplierReturn $sr): mixed => $sr->notes,
            'Created At' => fn (SupplierReturn $sr): mixed => $this->formatIso8601($sr->created_at),
        ];
    }
}
