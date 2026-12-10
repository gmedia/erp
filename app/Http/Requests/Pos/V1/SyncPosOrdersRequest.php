<?php

namespace App\Http\Requests\Pos\V1;

use App\Http\Requests\Pos\V1\Concerns\HasPosOrderRules;
use App\Http\Requests\Pos\V1\Concerns\HasPosPaymentRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi sinkronisasi batch pesanan offline POS native (T6C-POS-PR8, #1259).
 *
 * Satu pesan boleh membawa `orders` berisi 1..50 pesanan dari antrean Drift; payload pesanan
 * tunggal (tanpa pembungkus `orders`) dinormalisasi otomatis. Aturan baris/pembayaran dipakai
 * bersama checkout online agar kontrak payload tetap identik.
 */
class SyncPosOrdersRequest extends FormRequest
{
    use HasPosOrderRules, HasPosPaymentRules;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'orders' => ['required', 'array', 'min:1', 'max:50'],
            'orders.*.client_idempotency_key' => ['required', 'bail', 'regex:/\A[A-Za-z0-9._:-]{8,100}\z/'],
            'orders.*.client_ref_id' => ['nullable', 'string', 'max:100'],
            'orders.*.mode' => ['nullable', 'in:checkout,open_bill'],
            'orders.*.transacted_at' => ['required', 'date_format:Y-m-d H:i:s'],
            'orders.*.pos_shift_id' => ['nullable', 'integer', 'min:1'],
            'orders.*.initiate_only' => ['nullable', 'boolean'],
        ];

        foreach ($this->posOrderFieldsRules() as $key => $rule) {
            $rules['orders.*.' . $key] = $rule;
        }

        foreach ($this->posOrderItemRules() as $key => $rule) {
            $rules['orders.*.' . $key] = $rule;
        }

        foreach ($this->posPaymentRules(required: false) as $key => $rule) {
            $rules['orders.*.' . $key] = $rule;
        }

        return $rules;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('orders')) {
            $this->merge(['orders' => [$this->all()]]);
        }
    }
}
