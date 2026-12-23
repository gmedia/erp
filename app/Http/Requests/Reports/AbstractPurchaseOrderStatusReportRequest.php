<?php

namespace App\Http\Requests\Reports;

use App\Http\Requests\Reports\Concerns\ForcesBranchScopeOnReportRequest;
use Illuminate\Validation\Rule;

abstract class AbstractPurchaseOrderStatusReportRequest extends AbstractReportRequest
{
    use ForcesBranchScopeOnReportRequest;

    protected function purchaseOrderStatusRules(): array
    {
        return array_merge(
            $this->searchRules(),
            $this->supplierWarehouseProductRules(),
            [
                'status' => [
                    'nullable',
                    'string',
                    Rule::in([
                        'draft',
                        'pending_approval',
                        'confirmed',
                        'rejected',
                        'partially_received',
                        'fully_received',
                        'cancelled',
                        'closed',
                    ]),
                ],
                'status_category' => [
                    'nullable',
                    'string',
                    Rule::in([
                        'not_started',
                        'outstanding',
                        'partially_received',
                        'closed',
                        'cancelled',
                    ]),
                ],
                'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            ],
            $this->dateRangeRules(),
            $this->sortByEnumRules([
                'po_number',
                'purchase_order_po_number',
                'supplier_name',
                'warehouse_name',
                'order_date',
                'expected_delivery_date',
                'purchase_order_expected_delivery_date',
                'status',
                'purchase_order_status',
                'status_category',
                'purchase_order_status_category',
                'ordered_quantity',
                'received_quantity',
                'outstanding_quantity',
                'receipt_progress_percent',
                'grand_total',
            ]),
            $this->sortDirectionRules(),
        );
    }
}
