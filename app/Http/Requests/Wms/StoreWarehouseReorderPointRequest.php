<?php

namespace App\Http\Requests\Wms;

use App\Http\Requests\AuthorizedFormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi titik pemesanan ulang baru (T2B-PR5, #1000).
 *
 * Kecocokan cabang (warehouse harus di cabang yang diizinkan) diperiksa controller, bukan di sini,
 * agar cross-branch selalu 404/403 seragam dan tidak menjadi oracle validasi.
 */
class StoreWarehouseReorderPointRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'product_id' => [
                'required',
                'integer',
                Rule::exists('products', 'id'),
                Rule::unique('warehouse_reorder_points', 'product_id')
                    ->where(fn ($query) => $query->where('warehouse_id', $this->input('warehouse_id'))),
            ],
            'min_qty' => ['required', 'numeric', 'min:0'],
            'max_qty' => ['nullable', 'numeric', 'gte:min_qty'],
            'reorder_qty' => ['required', 'numeric', 'gt:0'],
            'preferred_supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')],
            'lead_time_days' => ['nullable', 'integer', 'between:0,365'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
