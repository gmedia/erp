<?php

namespace App\Http\Resources\Manufacturing;

use App\Models\QcInspectionPlan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource rencana inspeksi mutu (T6B-PR3, #1334).
 *
 * `id` numerik tetap tersedia untuk payload FK; `ulid` dipakai di URL (Rule 10).
 *
 * @property QcInspectionPlan $resource
 */
class QcInspectionPlanResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'company_id' => $this->resource->company_id,
            'branch_id' => $this->resource->branch_id,
            'code' => $this->resource->code,
            'name' => $this->resource->name,
            'stage' => $this->resource->stage,
            'product_id' => $this->resource->product_id,
            'product_category_id' => $this->resource->product_category_id,
            'criteria' => $this->resource->criteria,
            'is_active' => $this->resource->is_active,
            'notes' => $this->resource->notes,
            'branch' => $this->whenLoaded('branch', fn (): ?array => $this->resource->branch === null ? null : [
                'id' => $this->resource->branch->id,
                'ulid' => $this->resource->branch->ulid,
                'name' => $this->resource->branch->name,
            ]),
            'product' => $this->whenLoaded('product', fn (): ?array => $this->resource->product === null ? null : [
                'id' => $this->resource->product->id,
                'ulid' => $this->resource->product->ulid,
                'code' => $this->resource->product->code,
                'name' => $this->resource->product->name,
            ]),
            'product_category' => $this->whenLoaded('productCategory', fn (): ?array => $this->resource->productCategory === null ? null : [
                'id' => $this->resource->productCategory->id,
                'ulid' => $this->resource->productCategory->ulid,
                'name' => $this->resource->productCategory->name,
            ]),
            'created_at' => $this->resource->created_at,
            'updated_at' => $this->resource->updated_at,
        ];
    }
}
