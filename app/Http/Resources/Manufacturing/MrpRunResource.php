<?php

namespace App\Http\Resources\Manufacturing;

use App\Models\MrpRun;
use App\Models\MrpRunLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * MRP Run (T4B-PR4, #1096). `lines` hanya dimuat pada respons detail (relasi `lines` sudah di-load).
 * JSON memuat `id` + `ulid`; FK di payload memakai id numerik.
 *
 * @property MrpRun $resource
 *
 * @mixin MrpRun
 */
class MrpRunResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $run = $this->resource;

        return [
            'id' => $run->id,
            'ulid' => $run->ulid,
            'run_number' => $run->run_number,
            'status' => $run->status,
            'company_id' => $run->company_id,
            'branch_id' => $run->branch_id,
            'branch' => $run->branch?->only(['id', 'name']),
            'warehouse_id' => $run->warehouse_id,
            'warehouse' => $run->warehouse?->only(['id', 'code', 'name']),
            'horizon_date' => $run->horizon_date->toDateString(),
            'total_items_analyzed' => $run->total_items_analyzed,
            'shortage_items_count' => $run->shortage_items_count,
            'generated_pr_count' => $run->generated_pr_count,
            'generated_mo_count' => $run->generated_mo_count,
            'notes' => $run->notes,
            'created_by' => $run->created_by,
            'creator' => $run->creator?->only(['id', 'name']),
            'created_at' => $run->created_at?->toISOString(),
            'lines' => $run->relationLoaded('lines')
                ? $run->lines->map(fn (MrpRunLine $line): array => $this->line($line))->values()->all()
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function line(MrpRunLine $line): array
    {
        return [
            'id' => $line->id,
            'product_id' => $line->product_id,
            'product' => $line->product->only(['id', 'code', 'name']),
            'warehouse_id' => $line->warehouse_id,
            'warehouse' => $line->warehouse->only(['id', 'code', 'name']),
            'so_gross_demand_qty' => $line->so_gross_demand_qty,
            'mo_gross_demand_qty' => $line->mo_gross_demand_qty,
            'gross_demand_qty' => $line->gross_demand_qty,
            'on_hand_qty' => $line->on_hand_qty,
            'reserved_qty' => $line->reserved_qty,
            'inbound_po_qty' => $line->inbound_po_qty,
            'inbound_mo_qty' => $line->inbound_mo_qty,
            'min_qty' => $line->min_qty,
            'net_available_qty' => $line->net_available_qty,
            'net_shortage_qty' => $line->net_shortage_qty,
            'recommended_action' => $line->recommended_action,
            'bom_version_id' => $line->bom_version_id,
            'bom_version' => $line->bomVersion?->only(['id', 'ulid', 'version_number']),
            'generated_purchase_request_id' => $line->generated_purchase_request_id,
            'generated_purchase_request' => $line->generatedPurchaseRequest?->only(['id', 'pr_number', 'status']),
            'generated_production_order_id' => $line->generated_production_order_id,
            'generated_production_order' => $line->generatedProductionOrder?->only(['id', 'ulid', 'order_number', 'status']),
        ];
    }
}
