<?php

namespace App\Http\Requests\Wms;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi ubah serial produk (T2B-PR3, #1014).
 *
 * Hanya garansi dan catatan yang boleh diubah. Identitas, relasi, dan status serial ditolak `missing`.
 * Dipakai controller via `createFrom` setelah cek cabang (404 seragam) agar tidak tervalidasi otomatis lebih dulu.
 */
class ProductSerialUpdateRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'warranty_end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'serial_number' => ['missing'],
            'product_id' => ['missing'],
            'warehouse_id' => ['missing'],
            'branch_id' => ['missing'],
            'status' => ['missing'],
            'product_lot_id' => ['missing'],
            'goods_receipt_item_id' => ['missing'],
            'delivery_order_item_id' => ['missing'],
        ];
    }
}
