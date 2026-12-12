<?php

namespace App\Http\Resources\Manufacturing;

use App\Models\QcInspection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource catatan inspeksi mutu (T6B-PR3, #1334).
 *
 * `compliance_pct` adalah rasio lolos / diinspeksi (persen, 2 desimal, BCMath).
 * `id` numerik untuk payload FK; `ulid` untuk URL.
 *
 * @property QcInspection $resource
 */
class QcInspectionResource extends JsonResource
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
            'qc_inspection_plan_id' => $this->resource->qc_inspection_plan_id,
            'inspection_number' => $this->resource->inspection_number,
            'source_type' => $this->resource->source_type,
            'source_id' => $this->resource->source_id,
            'product_id' => $this->resource->product_id,
            'product_lot_id' => $this->resource->product_lot_id,
            'inspected_qty' => $this->resource->inspected_qty,
            'passed_qty' => $this->resource->passed_qty,
            'failed_qty' => $this->resource->failed_qty,
            'compliance_pct' => $this->resource->compliancePct(),
            'status' => $this->resource->status,
            'inspector_user_id' => $this->resource->inspector_user_id,
            'inspected_at' => $this->resource->inspected_at,
            'results' => $this->resource->results,
            'notes' => $this->resource->notes,
            'branch' => $this->whenLoaded('branch', fn (): ?array => $this->resource->branch === null ? null : [
                'id' => $this->resource->branch->id,
                'ulid' => $this->resource->branch->ulid,
                'name' => $this->resource->branch->name,
            ]),
            'plan' => $this->whenLoaded('plan', fn (): ?array => $this->resource->plan === null ? null : [
                'id' => $this->resource->plan->id,
                'ulid' => $this->resource->plan->ulid,
                'code' => $this->resource->plan->code,
                'name' => $this->resource->plan->name,
                'stage' => $this->resource->plan->stage,
            ]),
            'product' => $this->whenLoaded('product', fn (): ?array => $this->resource->product === null ? null : [
                'id' => $this->resource->product->id,
                'ulid' => $this->resource->product->ulid,
                'code' => $this->resource->product->code,
                'name' => $this->resource->product->name,
            ]),
            'product_lot' => $this->whenLoaded('productLot', fn (): ?array => $this->resource->productLot === null ? null : [
                'id' => $this->resource->productLot->id,
                'ulid' => $this->resource->productLot->ulid,
                'lot_number' => $this->resource->productLot->lot_number,
                'status' => $this->resource->productLot->status,
            ]),
            'inspector' => $this->whenLoaded('inspector', fn (): ?array => $this->resource->inspector === null ? null : [
                'id' => $this->resource->inspector->id,
                'name' => $this->resource->inspector->name,
            ]),
            'created_at' => $this->resource->created_at,
            'updated_at' => $this->resource->updated_at,
        ];
    }
}
