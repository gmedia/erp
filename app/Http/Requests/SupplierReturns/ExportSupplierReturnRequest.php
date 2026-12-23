<?php

namespace App\Http\Requests\SupplierReturns;

class ExportSupplierReturnRequest extends AbstractSupplierReturnListingRequest
{
    public function rules(): array
    {
        return $this->supplierReturnListingRules(
            'return_number,return_date,reason,status,created_at',
            'purchase_order_id',
            'goods_receipt_id',
            'supplier_id',
            'warehouse_id',
        );
    }
}
