<?php

namespace App\Http\Resources\Manufacturing;

use App\Models\SubcontractComponentIssue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pengeluaran komponen subkontrak (T6B-PR5, #1343). JSON memuat `id` + `ulid`.
 *
 * @property SubcontractComponentIssue $resource
 *
 * @mixin SubcontractComponentIssue
 */
class SubcontractComponentIssueResource extends JsonResource
{
    public const RELATIONS = [
        'order:id,ulid,order_number,status,company_id,branch_id',
        'product:id,code,name,unit_id,tracking_mode',
        'product.unit:id,name,symbol',
        'productLot:id,ulid,lot_number,product_id,warehouse_id',
        'warehouse:id,code,name,branch_id',
        'warehouseBin:id,ulid,code,warehouse_id',
        'stockMovement:id,movement_type,reference_type,reference_id,source_line_id,quantity_out,moved_at',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $issue = $this->resource;

        return [
            'id' => $issue->id,
            'ulid' => $issue->ulid,
            'company_id' => $issue->company_id,
            'subcontract_order_id' => $issue->subcontract_order_id,
            'order' => $issue->order->only(['id', 'ulid', 'order_number', 'status']),
            'product_id' => $issue->product_id,
            'product' => $issue->product->only(['id', 'code', 'name', 'tracking_mode']),
            'unit' => $issue->product->unit->only(['id', 'name', 'symbol']),
            'product_lot_id' => $issue->product_lot_id,
            'product_lot' => $issue->productLot?->only(['id', 'ulid', 'lot_number']),
            'warehouse_id' => $issue->warehouse_id,
            'warehouse' => $issue->warehouse->only(['id', 'code', 'name']),
            'warehouse_bin_id' => $issue->warehouse_bin_id,
            'warehouse_bin' => $issue->warehouseBin?->only(['id', 'ulid', 'code']),
            'quantity' => (string) $issue->quantity,
            'unit_cost' => (string) $issue->unit_cost,
            'issued_at' => $issue->issued_at->toIso8601String(),
            'stock_movement_id' => $issue->stock_movement_id,
            'stock_movement' => $issue->stockMovement === null ? null : [
                'id' => $issue->stockMovement->id,
                'movement_type' => $issue->stockMovement->movement_type,
                'quantity_out' => (string) $issue->stockMovement->quantity_out,
                'moved_at' => $issue->stockMovement->moved_at->toIso8601String(),
            ],
            'notes' => $issue->notes,
            'created_at' => $issue->created_at?->toIso8601String(),
            'updated_at' => $issue->updated_at?->toIso8601String(),
        ];
    }
}
