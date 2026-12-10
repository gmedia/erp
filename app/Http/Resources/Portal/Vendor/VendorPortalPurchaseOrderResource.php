<?php

namespace App\Http\Resources\Portal\Vendor;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property PurchaseOrder $resource
 */
class VendorPortalPurchaseOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $items = [];

        if ($this->resource->relationLoaded('items')) {
            $items = $this->resource->items
                ->map(static fn (PurchaseOrderItem $item): array => [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_name' => $item->product->name,
                    'unit' => $item->unit->name,
                    'quantity' => (string) $item->quantity,
                    'quantity_received' => (string) $item->quantity_received,
                    'unit_price' => (string) $item->unit_price,
                    'discount_percent' => (string) $item->discount_percent,
                    'tax_percent' => (string) $item->tax_percent,
                    'line_total' => (string) $item->line_total,
                    'notes' => $item->notes,
                ])
                ->values()
                ->all();
        }

        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'po_number' => $this->resource->po_number,
            'order_date' => $this->resource->order_date->toDateString(),
            'expected_delivery_date' => $this->resource->expected_delivery_date?->toDateString(),
            'payment_terms' => $this->resource->payment_terms,
            'currency' => $this->resource->currency,
            'subtotal' => (string) $this->resource->subtotal,
            'tax_amount' => (string) $this->resource->tax_amount,
            'discount_amount' => (string) $this->resource->discount_amount,
            'grand_total' => (string) $this->resource->grand_total,
            'status' => $this->resource->status,
            'notes' => $this->resource->notes,
            'items_count' => $this->whenCounted('items'),
            'supplier_acknowledged_at' => $this->resource->supplier_acknowledged_at?->toIso8601String(),
            'items' => $items,
        ];
    }
}
