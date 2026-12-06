<?php

namespace App\Http\Requests\Wms;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\WarehouseReorderPoint;
use Illuminate\Validation\Rule;

/**
 * Validasi pembaruan titik pemesanan ulang (T2B-PR5, #1000).
 *
 * Pasangan (warehouse_id, product_id) unik; baris yang sedang diubah dikecualikan dari pengecekan.
 */
class UpdateWarehouseReorderPointRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var WarehouseReorderPoint|null $current */
        $current = $this->route('warehouseReorderPoint');
        $warehouseId = $this->input('warehouse_id', $current?->warehouse_id);

        return [
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'product_id' => [
                'required',
                'integer',
                Rule::exists('products', 'id'),
                Rule::unique('warehouse_reorder_points', 'product_id')
                    ->where(fn ($query) => $query->where('warehouse_id', $warehouseId))
                    ->ignore($current?->id),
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
