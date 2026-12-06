<?php

namespace App\Http\Resources\Wms;

use App\Models\LandedCost;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property LandedCost $resource
 */
class LandedCostResource extends JsonResource
{
    /**
     * JSON memuat `id` (untuk FK) dan `ulid` (untuk URL publik, Core Rule 10).
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'landed_cost_number' => $this->resource->landed_cost_number,
            'company_id' => $this->resource->company_id,
            'branch_id' => $this->resource->branch_id,
            'goods_receipt_id' => $this->resource->goods_receipt_id,
            'cost_date' => $this->resource->cost_date->toDateString(),
            'allocation_method' => $this->resource->allocation_method,
            'currency' => $this->resource->currency,
            'exchange_rate' => $this->resource->exchange_rate,
            'total_cost' => $this->resource->total_cost,
            'base_total_cost' => $this->resource->base_total_cost,
            'status' => $this->resource->status,
            'notes' => $this->resource->notes,
            'posted_at' => $this->resource->posted_at,
            'cancelled_at' => $this->resource->cancelled_at,
            'lines' => $this->whenLoaded('lines', fn (): array => $this->resource->lines->map(fn ($line): array => [
                'id' => $line->id,
                'cost_type' => $line->cost_type,
                'description' => $line->description,
                'supplier_id' => $line->supplier_id,
                'supplier_bill_id' => $line->supplier_bill_id,
                'credit_account_id' => $line->credit_account_id,
                'amount' => $line->amount,
                'base_amount' => $line->base_amount,
            ])->all()),
            'allocations' => $this->whenLoaded('allocations', fn (): array => $this->resource->allocations->map(fn ($allocation): array => [
                'id' => $allocation->id,
                'goods_receipt_item_id' => $allocation->goods_receipt_item_id,
                'product_id' => $allocation->product_id,
                'warehouse_id' => $allocation->warehouse_id,
                'original_qty' => $allocation->original_qty,
                'remaining_qty_at_post' => $allocation->remaining_qty_at_post,
                'allocated_amount' => $allocation->allocated_amount,
                'inventory_amount' => $allocation->inventory_amount,
                'cogs_amount' => $allocation->cogs_amount,
                'unit_cost_delta' => $allocation->unit_cost_delta,
            ])->all()),
            'branch' => $this->whenLoaded('branch', fn (): ?array => $this->resource->branch === null ? null : [
                'id' => $this->resource->branch->id,
                'name' => $this->resource->branch->name,
            ]),
            'goods_receipt' => $this->whenLoaded('goodsReceipt', fn (): ?array => $this->resource->goodsReceipt === null ? null : [
                'id' => $this->resource->goodsReceipt->id,
                'gr_number' => $this->resource->goodsReceipt->gr_number,
                'status' => $this->resource->goodsReceipt->status,
            ]),
            'created_at' => $this->resource->created_at,
            'updated_at' => $this->resource->updated_at,
        ];
    }
}
