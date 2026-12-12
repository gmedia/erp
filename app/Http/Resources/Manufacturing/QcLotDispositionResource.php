<?php

namespace App\Http\Resources\Manufacturing;

use App\Models\QcLotDisposition;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource riwayat disposisi status lot (T6B-PR4, #1335).
 *
 * @property QcLotDisposition $resource
 */
class QcLotDispositionResource extends JsonResource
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
            'product_lot_id' => $this->resource->product_lot_id,
            'product_lot_ulid' => $this->resource->productLot->ulid,
            'qc_inspection_id' => $this->resource->qc_inspection_id,
            'qc_inspection_ulid' => $this->resource->inspection?->ulid,
            'from_status' => $this->resource->from_status,
            'to_status' => $this->resource->to_status,
            'reason' => $this->resource->reason,
            'disposed_by_user_id' => $this->resource->disposed_by_user_id,
            'disposed_by' => $this->whenLoaded('disposedBy', fn (): ?array => $this->resource->disposedBy === null ? null : [
                'id' => $this->resource->disposedBy->id,
                'name' => $this->resource->disposedBy->name,
            ]),
            'disposed_at' => $this->resource->disposed_at,
            'created_at' => $this->resource->created_at,
        ];
    }
}
