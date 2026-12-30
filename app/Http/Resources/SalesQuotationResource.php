<?php

namespace App\Http\Resources;

use App\Models\SalesQuotation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property SalesQuotation $resource
 *
 * @mixin SalesQuotation
 */
class SalesQuotationResource extends JsonResource
{
    /**
     * `ulid` adalah kunci URL publik; `id` tetap dikirim untuk FK dan payload (Rule 10).
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $quotation = $this->resource;

        return [
            'id' => $quotation->id,
            'ulid' => $quotation->ulid,
            'quotation_number' => $quotation->quotation_number,
            'customer' => $this->simple($quotation->customer->only(['id', 'name', 'category_id', 'email'])),
            'branch' => $this->simple($quotation->branch->only(['id', 'name'])),
            'company' => $this->simple($quotation->company?->only(['id', 'name'])),
            'department' => $this->simple($quotation->department?->only(['id', 'name'])),
            'creator' => $this->simple($quotation->creator?->only(['id', 'name'])),
            'quotation_date' => $quotation->quotation_date->toDateString(),
            'valid_until' => $quotation->valid_until?->toDateString(),
            'currency' => $quotation->currency,
            'subtotal' => $quotation->subtotal,
            'discount_amount' => $quotation->discount_amount,
            'tax_amount' => $quotation->tax_amount,
            'grand_total' => $quotation->grand_total,
            'status' => $quotation->status,
            'payment_terms' => $quotation->payment_terms,
            'notes' => $quotation->notes,
            'items' => $quotation->relationLoaded('items')
                ? $quotation->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'item_type' => $item->item_type,
                    'unit_id' => $item->unit_id,
                    'conversion_factor' => $item->conversionFactor(),
                    'account_id' => $item->account_id,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'price_source' => $item->price_source,
                    'discount_percent' => $item->discount_percent,
                    'tax_group_id' => $item->tax_group_id,
                    'tax_rule_id' => $item->tax_rule_id,
                    'tax_percent' => $item->tax_percent,
                    'is_tax_inclusive' => $item->is_tax_inclusive,
                    'tax_amount' => $item->tax_amount,
                    'line_total' => $item->line_total,
                    'sort_order' => $item->sort_order,
                    'product' => $this->simple($item->product?->only(['id', 'name'])),
                    'unit' => $this->simple($item->unit?->only(['id', 'name'])),
                    'account' => $this->simple($item->account?->only(['id', 'name'])),
                    'tax_group' => $this->simple($item->taxGroup?->only(['id', 'ulid', 'code', 'name'])),
                ])->values()->all()
                : null,
            'created_at' => $quotation->created_at?->toIso8601String(),
            'updated_at' => $quotation->updated_at?->toIso8601String(),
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
