<?php

namespace App\Http\Resources\Wms;

use App\Models\WarehousePickWave;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource gelombang picking (T5C1-PR4, #1317).
 *
 * `id` numerik tetap tersedia untuk payload FK; URL memakai `ulid`.
 *
 * @property WarehousePickWave $resource
 */
class WarehousePickWaveResource extends JsonResource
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
            'warehouse_id' => $this->resource->warehouse_id,
            'wave_number' => $this->resource->wave_number,
            'status' => $this->resource->status,
            'picking_mode' => $this->resource->picking_mode,
            'staging_bin_id' => $this->resource->staging_bin_id,
            'created_by_user_id' => $this->resource->created_by_user_id,
            'released_by_user_id' => $this->resource->released_by_user_id,
            'released_at' => $this->resource->released_at,
            'completed_at' => $this->resource->completed_at,
            'warehouse' => $this->whenLoaded('warehouse', fn (): array => [
                'id' => $this->resource->warehouse->id,
                'ulid' => $this->resource->warehouse->ulid,
                'code' => $this->resource->warehouse->code,
                'name' => $this->resource->warehouse->name,
                'branch_id' => $this->resource->warehouse->branch_id,
            ]),
            'staging_bin' => $this->whenLoaded('stagingBin', fn (): ?array => $this->resource->stagingBin === null ? null : [
                'id' => $this->resource->stagingBin->id,
                'ulid' => $this->resource->stagingBin->ulid,
                'code' => $this->resource->stagingBin->code,
                'barcode' => $this->resource->stagingBin->barcode,
            ]),
            'creator' => $this->whenLoaded('creator', fn (): array => [
                'id' => $this->resource->creator->id,
                'name' => $this->resource->creator->name,
            ]),
            'releaser' => $this->whenLoaded('releaser', fn (): ?array => $this->resource->releaser === null ? null : [
                'id' => $this->resource->releaser->id,
                'name' => $this->resource->releaser->name,
            ]),
            'tasks' => WarehousePickTaskResource::collection($this->whenLoaded('tasks')),
            'tasks_count' => $this->whenCounted('tasks'),
            'created_at' => $this->resource->created_at,
            'updated_at' => $this->resource->updated_at,
        ];
    }
}
