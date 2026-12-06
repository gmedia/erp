<?php

namespace App\Http\Requests\SalesOrders;

use App\Models\SalesOrder;
use Illuminate\Validation\Rule;

/**
 * Aturan PUT pesanan penjualan. Sama dengan store, tetapi `order_number` diabaikan untuk record ini.
 * Hanya berlaku untuk SO berstatus draft (diperiksa controller).
 */
class UpdateSalesOrderRequest extends StoreSalesOrderRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();

        $current = $this->route('sales_order');

        $rules['order_number'] = [
            'sometimes',
            'nullable',
            'string',
            'max:64',
            $current instanceof SalesOrder
                ? Rule::unique('sales_orders', 'order_number')->ignore($current->id)
                : Rule::unique('sales_orders', 'order_number'),
        ];

        return $rules;
    }
}
