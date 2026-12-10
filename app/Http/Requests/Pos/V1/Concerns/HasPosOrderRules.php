<?php

namespace App\Http\Requests\Pos\V1\Concerns;

use App\Models\PosOrder;

/**
 * Aturan validasi bersama checkout online dan pembaruan open bill POS (T6C-POS-PR7, #1256).
 */
trait HasPosOrderRules
{
    /**
     * @return array<string, mixed>
     */
    private function posOrderFieldsRules(): array
    {
        return [
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'tax_treatment' => ['nullable', 'in:' . PosOrder::TAX_TREATMENT_DIGUNGGUNG . ',' . PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE],
            'counterparty_name' => ['nullable', 'string', 'max:191'],
            'counterparty_npwp_16' => ['nullable', 'string', 'max:20'],
            'counterparty_nik' => ['nullable', 'string', 'max:20'],
            'counterparty_nitku_22' => ['nullable', 'string', 'max:30'],
            'counterparty_address' => ['nullable', 'string', 'max:500'],
            'discount_amount' => ['nullable', 'regex:/\A\d{1,13}(\.\d{1,2})?\z/'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function posOrderItemRules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.unit_id' => ['nullable', 'integer', 'min:1', 'exists:units,id'],
            'items.*.quantity' => ['required', 'regex:/\A\d{1,13}(\.\d{1,2})?\z/'],
            'items.*.unit_price' => ['nullable', 'regex:/\A\d{1,13}(\.\d{1,2})?\z/'],
            'items.*.discount_amount' => ['nullable', 'regex:/\A\d{1,13}(\.\d{1,2})?\z/'],
            'items.*.scanned_serial_numbers' => ['nullable', 'array', 'max:50'],
            'items.*.scanned_serial_numbers.*' => ['string', 'max:100'],
        ];
    }
}
