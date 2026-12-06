<?php

namespace App\Http\Resources\Wms;

use App\Models\StockMovementLot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Satu baris timeline traceability lot/serial. Dipakai bersama oleh lot trace dan serial trace
 * (T2B-PR3, #1014) agar format timeline tidak terduplikasi.
 *
 * @property StockMovementLot $resource
 */
class StockMovementLotTraceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $movement = $this->resource->stockMovement;

        return [
            'id' => $this->resource->id,
            'stock_movement_id' => $this->resource->stock_movement_id,
            'product_lot_id' => $this->resource->product_lot_id,
            'product_serial_id' => $this->resource->product_serial_id,
            'quantity' => $this->resource->quantity,
            'unit_cost' => $this->resource->unit_cost,
            'moved_at' => $movement->moved_at,
            'movement' => [
                'id' => $movement->id,
                'movement_type' => $movement->movement_type,
                'quantity_in' => $movement->quantity_in,
                'quantity_out' => $movement->quantity_out,
                'reference_type' => $movement->reference_type,
                'reference_id' => $movement->reference_id,
                'reference_number' => $movement->reference_number,
                'warehouse' => [
                    'id' => $movement->warehouse->id,
                    'code' => $movement->warehouse->code,
                    'name' => $movement->warehouse->name,
                ],
            ],
            'lot' => $this->whenLoaded('lot', fn (): ?array => $this->resource->lot === null ? null : [
                'id' => $this->resource->lot->id,
                'ulid' => $this->resource->lot->ulid,
                'lot_number' => $this->resource->lot->lot_number,
            ]),
            'serial' => $this->whenLoaded('serial', fn (): ?array => $this->resource->serial === null ? null : [
                'id' => $this->resource->serial->id,
                'ulid' => $this->resource->serial->ulid,
                'serial_number' => $this->resource->serial->serial_number,
            ]),
        ];
    }
}
