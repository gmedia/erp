<?php

namespace App\Http\Requests\DeliveryOrders;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Header & baris surat jalan (T1B-PR7). Dipakai untuk create (store) dan update (draft).
 *
 * Cek cabang SO dilakukan controller sebelum request ini divalidasi (zero cross-branch oracle).
 */
class SaveDeliveryOrderRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'delivery_date' => ['required', 'date'],
            'shipping_address' => ['nullable', 'string', 'max:2000'],
            'driver_name' => ['nullable', 'string', 'max:120'],
            'vehicle_number' => ['nullable', 'string', 'max:32'],
            'tracking_number' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            // Scope SO item (milik SO yang sama) diverifikasi di SaveDeliveryOrderDraftAction -> 422.
            'items.*.sales_order_item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity_delivered' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:9999999999999.99'],
            'items.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
            // T5C1-PR3: bin opsional; cakupan gudang/perusahaan divalidasi di BinAllocationService (422).
            'items.*.warehouse_bin_id' => ['nullable', 'integer', 'min:1'],
            'items.*.auto_allocate_bin' => ['sometimes', 'boolean'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
