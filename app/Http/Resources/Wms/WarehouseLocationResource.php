<?php

namespace App\Http\Resources\Wms;

use App\Models\WarehouseBin;
use App\Models\WarehouseRack;
use App\Models\WarehouseZone;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource gabungan hierarki lokasi gudang (T5C1-PR1, #1309).
 *
 * Memuat `id` numerik (untuk FK payload) dan `ulid` publik (untuk URL). Bentuk field mengikuti
 * tipe record: zona, rak, atau bin.
 *
 * @property WarehouseZone|WarehouseRack|WarehouseBin $resource
 */
class WarehouseLocationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $base = [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'company_id' => $this->resource->company_id,
            'warehouse_id' => $this->resource->warehouse_id,
            'code' => $this->resource->code,
            'is_active' => $this->resource->is_active,
            'warehouse' => $this->whenLoaded('warehouse', fn (): array => [
                'id' => $this->resource->warehouse->id,
                'ulid' => $this->resource->warehouse->ulid,
                'code' => $this->resource->warehouse->code,
                'name' => $this->resource->warehouse->name,
                'branch_id' => $this->resource->warehouse->branch_id,
            ]),
            'created_at' => $this->resource->created_at,
            'updated_at' => $this->resource->updated_at,
        ];

        if ($this->resource instanceof WarehouseZone) {
            return [
                ...$base,
                'name' => $this->resource->name,
                'zone_type' => $this->resource->zone_type,
                'temperature_class' => $this->resource->temperature_class,
            ];
        }

        if ($this->resource instanceof WarehouseRack) {
            return [
                ...$base,
                'name' => $this->resource->name,
                'warehouse_zone_id' => $this->resource->warehouse_zone_id,
                'aisle' => $this->resource->aisle,
                'max_weight_kg' => $this->resource->max_weight_kg,
                'zone' => $this->whenLoaded('zone', fn (): array => [
                    'id' => $this->resource->zone->id,
                    'ulid' => $this->resource->zone->ulid,
                    'code' => $this->resource->zone->code,
                    'name' => $this->resource->zone->name,
                ]),
            ];
        }

        return [
            ...$base,
            'warehouse_zone_id' => $this->resource->warehouse_zone_id,
            'warehouse_rack_id' => $this->resource->warehouse_rack_id,
            'barcode' => $this->resource->barcode,
            'level' => $this->resource->level,
            'position' => $this->resource->position,
            'bin_type' => $this->resource->bin_type,
            'max_weight_kg' => $this->resource->max_weight_kg,
            'max_volume_m3' => $this->resource->max_volume_m3,
            'max_units' => $this->resource->max_units,
            'pick_sequence' => $this->resource->pick_sequence,
            'is_pickable' => $this->resource->is_pickable,
            'is_putaway_allowed' => $this->resource->is_putaway_allowed,
            'zone' => $this->whenLoaded('zone', fn (): array => [
                'id' => $this->resource->zone->id,
                'ulid' => $this->resource->zone->ulid,
                'code' => $this->resource->zone->code,
                'name' => $this->resource->zone->name,
            ]),
            'rack' => $this->whenLoaded('rack', fn (): ?array => $this->resource->rack === null ? null : [
                'id' => $this->resource->rack->id,
                'ulid' => $this->resource->rack->ulid,
                'code' => $this->resource->rack->code,
                'name' => $this->resource->rack->name,
            ]),
        ];
    }
}
