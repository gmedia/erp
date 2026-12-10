<?php

namespace App\Http\Requests\Pos\V1;

use App\Models\PosRefund;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Refund tunai / retur produk pesanan POS ber-SoD (T6C-POS-PR9, #1260). Kuantitas wajib desimal
 * polos (menolak notasi ilmiah) dan kredensial supervisor wajib diisi.
 */
class RefundPosOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'client_idempotency_key' => ['required', 'string', 'max:100'],
            'refund_mode' => ['required', 'string', Rule::in([PosRefund::MODE_CASH, PosRefund::MODE_PRODUCT_RETURN])],
            'reason' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'refunded_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
            'supervisor_email' => ['required', 'email', 'max:255'],
            'supervisor_password' => ['required', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.pos_order_item_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'string', 'regex:/\A\d{1,13}(\.\d{1,4})?\z/'],
            'items.*.returned_lot_allocations' => ['nullable', 'array'],
        ];
    }
}
