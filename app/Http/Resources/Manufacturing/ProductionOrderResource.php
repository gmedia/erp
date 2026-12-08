<?php

namespace App\Http\Resources\Manufacturing;

use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Perintah produksi (T4B-PR3a, #1084). Pemanggil WAJIB eager-load {@see ProductionOrder::RESOURCE_RELATIONS}.
 * JSON memuat `id` + `ulid`; FK di payload memakai id numerik.
 *
 * @property ProductionOrder $resource
 *
 * @mixin ProductionOrder
 */
class ProductionOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $order = $this->resource;

        return [
            'id' => $order->id,
            'ulid' => $order->ulid,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'product_id' => $order->product_id,
            'product' => $order->product->only(['id', 'code', 'name', 'tracking_mode']),
            'quantity' => $order->quantity,
            'unit_id' => $order->unit_id,
            'unit' => $order->unit?->only(['id', 'name', 'symbol']),
            'branch_id' => $order->branch_id,
            'branch' => $order->branch?->only(['id', 'name']),
            'company_id' => $order->company_id,
            'bom_version_id' => $order->bom_version_id,
            'bom_version' => $order->bomVersion === null ? null : [
                'id' => $order->bomVersion->id,
                'ulid' => $order->bomVersion->ulid,
                'version_number' => $order->bomVersion->version_number,
                'status' => $order->bomVersion->status,
                'bom' => $order->bomVersion->header->only(['ulid', 'code', 'name']),
            ],
            'source_warehouse_id' => $order->source_warehouse_id,
            'source_warehouse' => $order->sourceWarehouse?->only(['id', 'code', 'name']),
            'target_warehouse_id' => $order->target_warehouse_id,
            'target_warehouse' => $order->targetWarehouse?->only(['id', 'code', 'name']),
            'department_id' => $order->department_id,
            'sales_order_id' => $order->sales_order_id,
            'sales_order' => $order->salesOrder?->only(['id', 'order_number']),
            'planned_start_date' => $order->planned_start_date?->toDateString(),
            'planned_end_date' => $order->planned_end_date?->toDateString(),
            'actual_start_date' => $order->actual_start_date?->toDateString(),
            'actual_end_date' => $order->actual_end_date?->toDateString(),
            'quantity_completed' => $order->quantity_completed,
            'quantity_scrapped' => $order->quantity_scrapped,
            'material_cost' => $order->material_cost,
            'overhead_cost' => $order->overhead_cost,
            'variance_cost' => $order->variance_cost,
            'total_cost' => $order->total_cost,
            'wip_journal' => $order->wipJournalEntry?->only(['id', 'entry_number']),
            'completion_journal' => $order->completionJournalEntry?->only(['id', 'entry_number']),
            'notes' => $order->notes,
            'submitted_by' => $order->submitted_by,
            'submitted_at' => $order->submitted_at?->toIso8601String(),
            'approved_by' => $order->approved_by,
            'approved_at' => $order->approved_at?->toIso8601String(),
            'released_by' => $order->released_by,
            'released_at' => $order->released_at?->toIso8601String(),
            'creator' => $order->creator?->only(['id', 'name']),
            'items' => $order->items->map(fn (ProductionOrderItem $item): array => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product' => $item->product->only(['id', 'code', 'name', 'tracking_mode']),
                'quantity_planned' => $item->quantity_planned,
                'quantity_used' => $item->quantity_used,
                'unit_id' => $item->unit_id,
                'unit' => $item->unit?->only(['id', 'name', 'symbol']),
                'waste_percentage' => $item->waste_percentage,
                'warehouse_id' => $item->warehouse_id,
                'warehouse' => $item->warehouse?->only(['id', 'code', 'name']),
                'product_lot_id' => $item->product_lot_id,
                'product_lot' => $item->productLot?->only(['id', 'ulid', 'lot_number']),
                'notes' => $item->notes,
            ])->values()->all(),
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];
    }
}
