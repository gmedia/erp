<?php

namespace App\Http\Resources\BlanketAgreements;

use App\Models\BlanketPurchaseAgreementItem;
use App\Models\Product;
use App\Models\Unit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property BlanketPurchaseAgreementItem $resource
 */
class BlanketPurchaseAgreementItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $item = $this->resource;
        $product = $item->relationLoaded('product') ? $item->product : null;
        $unit = $item->relationLoaded('unit') ? $item->unit : null;

        return [
            'id' => $item->id,
            'blanket_purchase_agreement_id' => $item->blanket_purchase_agreement_id,
            'product_id' => $item->product_id,
            'product' => $product instanceof Product ? [
                'id' => $product->id,
                'ulid' => $product->ulid,
                'code' => $product->code,
                'name' => $product->name,
            ] : null,
            'unit_id' => $item->unit_id,
            'unit' => $unit instanceof Unit ? [
                'id' => $unit->id,
                'name' => $unit->name,
                'symbol' => $unit->symbol,
            ] : null,
            'description' => $item->description,
            'agreed_unit_price' => (string) $item->agreed_unit_price,
            'contracted_qty' => (string) $item->contracted_qty,
            'released_qty' => (string) $item->released_qty,
            'remaining_qty' => $item->remainingQty(),
            'notes' => $item->notes,
            'created_at' => $item->created_at?->toIso8601String(),
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];
    }
}
