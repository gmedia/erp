<?php

namespace App\Http\Requests\SalesOrders;

use App\Models\SalesOrder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Aturan PUT pesanan penjualan (partial-PUT safe).
 *
 * - Kunci top-level (`customer_id`, `branch_id`, `order_date`, `items`) menjadi `sometimes` sehingga
 *   PUT parsial (mis. hanya `notes`) tidak gagal validasi dan tidak menimpa data lain.
 * - `expected_delivery_date` dibandingkan terhadap `order_date` yang dikirim, atau tersimpan bila tidak dikirim.
 * - `order_number` diabaikan untuk record ini (unik kecuali dirinya sendiri).
 * - Hanya berlaku untuk SO berstatus draft (diperiksa controller).
 */
class UpdateSalesOrderRequest extends StoreSalesOrderRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();

        foreach (['customer_id', 'branch_id', 'order_date', 'items'] as $key) {
            $rules[$key] = ['sometimes', ...array_filter(
                (array) $rules[$key],
                static fn (string $rule): bool => $rule !== 'required',
            )];
        }

        // Perbandingan tanggal dilakukan di withValidator() terhadap order_date efektif, bukan aturan
        // after_or_equal (yang akan membandingkan dengan null bila order_date tidak dikirim pada PUT parsial).
        $rules['expected_delivery_date'] = ['sometimes', 'nullable', 'date'];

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

    /**
     * Perbandingan tanggal pengiriman terhadap tanggal pesanan efektif (dikirim atau tersimpan).
     */
    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);

        $validator->after(function (Validator $validator): void {
            $delivery = $this->input('expected_delivery_date');

            if ($delivery === null || $delivery === '') {
                return;
            }

            $current = $this->route('sales_order');
            $orderDate = $this->input('order_date')
                ?? ($current instanceof SalesOrder ? $current->order_date->toDateString() : null);

            if ($orderDate !== null && strtotime((string) $delivery) < strtotime((string) $orderDate)) {
                $validator->errors()->add('expected_delivery_date', __('sales_orders.delivery_before_order_date'));
            }
        });
    }
}
