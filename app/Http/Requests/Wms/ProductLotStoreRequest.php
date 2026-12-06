<?php

namespace App\Http\Requests\Wms;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Wms\Concerns\ValidatesProductLotPayload;
use Illuminate\Validation\Validator;

/**
 * Validasi pembuatan lot produk (T2B-PR3, #1014).
 *
 * Field stok dan sistem (`qty_on_hand`, `qty_reserved`, `unit_cost`, `branch_id`) ditolak `missing`
 * agar tidak bisa disuntik dari API; nilainya diisi server di ProductLotController.
 * Cabang gudang diperiksa di controller sebelum validasi ini berjalan (404 seragam).
 */
class ProductLotStoreRequest extends AuthorizedFormRequest
{
    use ValidatesProductLotPayload;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'product_id' => ['required', $this->positiveIntRule(), 'exists:products,id'],
            'warehouse_id' => ['required', $this->positiveIntRule(), 'exists:warehouses,id'],
            'lot_number' => ['required', 'string', 'max:100'],
            'manufacture_date' => ['nullable', 'date_format:Y-m-d'],
            'expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['sometimes', 'required', 'in:active,quarantine'],
            'notes' => ['nullable', 'string', 'max:1000'],
            ...$this->rejectSystemFields(),
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->assertWarehouseHasBranch($validator),
            fn (Validator $validator) => $this->assertProductLotTracked($validator),
            fn (Validator $validator) => $this->assertExpiryNotBeforeManufacture(
                $validator,
                $this->input('manufacture_date'),
                $this->input('expiry_date'),
            ),
        ];
    }
}
