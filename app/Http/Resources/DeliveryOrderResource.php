<?php

namespace App\Http\Resources;

use App\Models\DeliveryOrder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property DeliveryOrder $resource
 *
 * @mixin DeliveryOrder
 */
class DeliveryOrderResource extends JsonResource
{
    /**
     * `ulid` adalah kunci URL publik; `id` tetap dikirim untuk FK dan payload (Rule 10).
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $delivery = $this->resource;

        return [
            'id' => $delivery->id,
            'ulid' => $delivery->ulid,
            'delivery_number' => $delivery->delivery_number,
            'sales_order' => $this->simple($delivery->salesOrder?->only(['id', 'ulid', 'order_number'])),
            'customer' => $this->simple($delivery->customer->only(['id', 'name'])),
            'branch' => $this->simple($delivery->branch?->only(['id', 'name'])),
            'warehouse' => $this->simple($delivery->warehouse->only(['id', 'name', 'branch_id'])),
            'company' => $this->simple($delivery->company?->only(['id', 'name'])),
            'journal_entry' => $this->simple($delivery->journalEntry?->only(['id', 'entry_number'])),
            'delivery_date' => $delivery->delivery_date->toDateString(),
            'shipping_address' => $delivery->shipping_address,
            'driver_name' => $delivery->driver_name,
            'vehicle_number' => $delivery->vehicle_number,
            'tracking_number' => $delivery->tracking_number,
            'status' => $delivery->status,
            'total_cogs' => number_format(
                (float) $delivery->items->sum(fn ($item): float => (float) $item->cogs_amount),
                2,
                '.',
                '',
            ),
            'notes' => $delivery->notes,
            'dispatched_at' => $delivery->dispatched_at?->toIso8601String(),
            'items' => $delivery->relationLoaded('items')
                ? $delivery->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'sales_order_item_id' => $item->sales_order_item_id,
                    'product' => $this->simple($item->product->only(['id', 'name'])),
                    'unit' => $this->simple($item->unit?->only(['id', 'name'])),
                    'conversion_factor' => $item->conversionFactor(),
                    'warehouse_bin_id' => $item->warehouse_bin_id,
                    'quantity_ordered' => $item->quantity_ordered,
                    'quantity_delivered' => $item->quantity_delivered,
                    'unit_cost' => $item->unit_cost,
                    'cogs_amount' => $item->cogs_amount,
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
