<?php

namespace App\Http\Resources\Manufacturing;

use App\Models\BomRouting;
use App\Models\BomRoutingOperation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Routing BOM (Track 6B, T6B-PR1, #1332). Pemanggil WAJIB eager-load {@see BomRouting::RESOURCE_RELATIONS}.
 * Biaya standar dihitung murni dengan BCMath di model (tanpa float).
 *
 * @property BomRouting $resource
 *
 * @mixin BomRouting
 */
class BomRoutingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $routing = $this->resource;
        $batchSize = (string) $routing->billOfMaterial->version->standard_batch_size;

        return [
            'id' => $routing->id,
            'ulid' => $routing->ulid,
            'company_id' => $routing->company_id,
            'bill_of_material_id' => $routing->bill_of_material_id,
            'bill_of_material' => [
                'id' => $routing->billOfMaterial->id,
                'bom_version_id' => $routing->billOfMaterial->bom_version_id,
                'finished_product_id' => $routing->billOfMaterial->finished_product_id,
                'raw_material_id' => $routing->billOfMaterial->raw_material_id,
                'bom_version' => $routing->billOfMaterial->version->only(['id', 'ulid', 'bom_header_id', 'standard_batch_size']),
            ],
            'code' => $routing->code,
            'name' => $routing->name,
            'is_default' => $routing->is_default,
            'is_active' => $routing->is_active,
            'notes' => $routing->notes,
            'standard_batch_size' => $batchSize,
            'standard_cost_per_unit' => $routing->standardCostPerUnit(),
            'standard_setup_cost' => $routing->standardSetupCost(),
            'standard_cost_for_batch' => $routing->standardCostForBatch($batchSize),
            'operations' => $routing->operations->map(fn (BomRoutingOperation $operation): array => [
                'id' => $operation->id,
                'sequence' => $operation->sequence,
                'work_center_id' => $operation->work_center_id,
                'work_center' => $operation->workCenter->only(['id', 'ulid', 'code', 'name']),
                'operation_name' => $operation->operation_name,
                'setup_minutes' => $operation->setup_minutes,
                'run_minutes_per_unit' => $operation->run_minutes_per_unit,
                'notes' => $operation->notes,
            ])->values()->all(),
            'created_at' => $routing->created_at?->toIso8601String(),
            'updated_at' => $routing->updated_at?->toIso8601String(),
        ];
    }
}
