<?php

namespace App\Http\Resources;

use App\Models\SalesReturn;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Retur penjualan O2C (T1B-PR8).
 *
 * `ulid` adalah kunci URL publik; `id` tetap dikirim untuk FK dan payload (Rule 10).
 * Relasi WAJIB di-eager-load oleh pemanggil (lihat {@see SalesReturn::RESOURCE_RELATIONS}); resource
 * hanya membaca relasi yang sudah dimuat sehingga tidak memicu N+1.
 *
 * @property SalesReturn $resource
 *
 * @mixin SalesReturn
 */
class SalesReturnResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $return = $this->resource;

        return [
            'id' => $return->id,
            'ulid' => $return->ulid,
            'return_number' => $return->return_number,
            'status' => $return->status,
            'return_date' => $return->return_date->toDateString(),
            'reason' => $return->reason,
            'notes' => $return->notes,
            'customer' => $this->simple($return->customer?->only(['id', 'name'])),
            'branch' => $this->simple($return->branch?->only(['id', 'name'])),
            'warehouse' => $this->simple($return->warehouse?->only(['id', 'name', 'branch_id'])),
            'sales_order' => $this->simple($return->salesOrder?->only(['id', 'ulid', 'order_number'])),
            'delivery_order' => $this->simple($return->deliveryOrder?->only(['id', 'ulid', 'delivery_number'])),
            'customer_invoice' => $this->simple($return->customerInvoice?->only(['id', 'ulid', 'invoice_number'])),
            'credit_note' => $this->simple($return->creditNote?->only(['id', 'ulid', 'credit_note_number', 'status'])),
            'tax_invoice' => $this->simple($return->taxInvoice?->only(['id', 'ulid', 'tax_invoice_number', 'document_kind', 'status'])),
            'subtotal' => $return->subtotal,
            'tax_amount' => $return->tax_amount,
            'grand_total' => $return->grand_total,
            'confirmed_at' => $return->confirmed_at?->toIso8601String(),
            'cancelled_at' => $return->cancelled_at?->toIso8601String(),
            'items' => $return->relationLoaded('items')
                ? $return->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'delivery_order_item_id' => $item->delivery_order_item_id,
                    'sales_order_item_id' => $item->sales_order_item_id,
                    'product' => $this->simple($item->product?->only(['id', 'name'])),
                    'unit' => $this->simple($item->unit?->only(['id', 'name'])),
                    'conversion_factor' => $item->conversionFactor(),
                    'tax_group_id' => $item->tax_group_id,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'unit_cost' => $item->unit_cost,
                    'cogs_amount' => $item->cogs_amount,
                    'subtotal' => $item->subtotal,
                    'tax_amount' => $item->tax_amount,
                    'line_total' => $item->line_total,
                    'notes' => $item->notes,
                ])->values()->all()
                : [],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $value
     * @return array<string, mixed>|null
     */
    private function simple(?array $value): ?array
    {
        return $value === null || $value === [] ? null : $value;
    }
}
