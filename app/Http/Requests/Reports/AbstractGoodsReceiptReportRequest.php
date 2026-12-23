<?php

namespace App\Http\Requests\Reports;

use App\Http\Requests\Reports\Concerns\ForcesBranchScopeOnReportRequest;
use Illuminate\Validation\Rule;

abstract class AbstractGoodsReceiptReportRequest extends AbstractReportRequest
{
    use ForcesBranchScopeOnReportRequest;

    protected function goodsReceiptRules(): array
    {
        return array_merge(
            $this->searchRules(),
            $this->supplierWarehouseProductRules(),
            [
                'status' => ['nullable', 'string', Rule::in(['draft', 'confirmed', 'cancelled'])],
                'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            ],
            $this->dateRangeRules(),
            $this->sortByEnumRules([
                'gr_number',
                'goods_receipt_gr_number',
                'receipt_date',
                'goods_receipt_receipt_date',
                'status',
                'goods_receipt_status',
                'po_number',
                'purchase_order_po_number',
                'supplier_name',
                'warehouse_name',
                'item_count',
                'total_received_quantity',
                'total_accepted_quantity',
                'total_rejected_quantity',
                'total_receipt_value',
            ]),
            $this->sortDirectionRules(),
        );
    }
}
