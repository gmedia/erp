<?php

namespace App\Http\Requests\PurchaseRfqs;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Validator;

class AwardPurchaseRfqRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['bail', 'nullable', StrictPositiveInt::rule(), 'exists:suppliers,id'],
            'purchase_rfq_supplier_id' => ['bail', 'nullable', StrictPositiveInt::rule()],
            'warehouse_id' => ['bail', 'nullable', StrictPositiveInt::rule(), 'exists:warehouses,id'],
            'order_date' => ['nullable', 'date_format:Y-m-d'],
            'expected_delivery_date' => ['nullable', 'date_format:Y-m-d'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'shipping_address' => ['nullable', 'string', 'max:1000'],
            'item_ids' => ['nullable', 'array'],
            'item_ids.*' => ['bail', 'required', 'distinct', StrictPositiveInt::rule()],
            'selected_item_ids' => ['nullable', 'array'],
            'selected_item_ids.*' => ['bail', 'required', 'distinct', StrictPositiveInt::rule()],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->filled('supplier_id') && ! $this->filled('purchase_rfq_supplier_id')) {
                    $validator->errors()->add(
                        'supplier_id',
                        __('purchase_rfq.invalid_reference', ['attribute' => 'supplier']),
                    );
                }
            },
        ];
    }
}
