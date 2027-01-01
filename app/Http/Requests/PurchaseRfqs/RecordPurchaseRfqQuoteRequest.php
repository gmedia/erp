<?php

namespace App\Http\Requests\PurchaseRfqs;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Validator;

class RecordPurchaseRfqQuoteRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['bail', 'nullable', StrictPositiveInt::rule(), 'exists:suppliers,id'],
            'purchase_rfq_supplier_id' => ['bail', 'nullable', StrictPositiveInt::rule()],
            'purchase_rfq_item_id' => ['bail', 'nullable', StrictPositiveInt::rule()],
            'item_id' => ['bail', 'nullable', StrictPositiveInt::rule()],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'lead_time_days' => ['nullable', 'integer', 'min:0'],
            'validity_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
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

                if (! $this->filled('purchase_rfq_item_id') && ! $this->filled('item_id')) {
                    $validator->errors()->add(
                        'purchase_rfq_item_id',
                        __('purchase_rfq.invalid_reference', ['attribute' => 'item']),
                    );
                }
            },
        ];
    }
}
