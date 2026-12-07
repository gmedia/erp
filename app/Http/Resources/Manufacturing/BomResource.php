<?php

namespace App\Http\Resources\Manufacturing;

use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * BOM berversi (T4B-PR2, #1080). Pemanggil WAJIB eager-load {@see BomHeader::RESOURCE_RELATIONS}.
 * Lampiran tidak diekspos sebagai path mentah; hanya penanda `has_attachment` per versi.
 *
 * @property BomHeader $resource
 *
 * @mixin BomHeader
 */
class BomResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $header = $this->resource;
        $versions = $header->versions;

        return [
            'id' => $header->id,
            'ulid' => $header->ulid,
            'code' => $header->code,
            'name' => $header->name,
            'description' => $header->description,
            'is_active' => $header->is_active,
            'company_id' => $header->company_id,
            'finished_product_id' => $header->finished_product_id,
            'finished_product' => $header->finishedProduct->only(['id', 'code', 'name']),
            'branch' => $header->branch?->only(['id', 'name']),
            'active_version_number' => $versions->firstWhere('status', BomVersion::STATUS_ACTIVE)?->version_number,
            'versions_count' => $versions->count(),
            'versions' => $versions->map(fn (BomVersion $version): array => $this->version($version))->values()->all(),
            'created_at' => $header->created_at?->toIso8601String(),
            'updated_at' => $header->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function version(BomVersion $version): array
    {
        return [
            'id' => $version->id,
            'ulid' => $version->ulid,
            'version_number' => $version->version_number,
            'status' => $version->status,
            'standard_batch_size' => $version->standard_batch_size,
            'standard_overhead_cost' => $version->standard_overhead_cost,
            'effective_from' => $version->effective_from?->toDateString(),
            'effective_to' => $version->effective_to?->toDateString(),
            'notes' => $version->notes,
            'has_attachment' => $version->attachment_path !== null,
            'lines' => $version->lines->map(fn (BillOfMaterial $line): array => [
                'id' => $line->id,
                'raw_material_id' => $line->raw_material_id,
                'raw_material' => $line->rawMaterial->only(['id', 'code', 'name']),
                'quantity' => $line->quantity,
                'waste_percentage' => $line->waste_percentage,
                'unit_id' => $line->unit_id,
                'unit' => $line->unit->only(['id', 'name']),
                'sequence' => $line->sequence,
                'notes' => $line->notes,
            ])->values()->all(),
        ];
    }
}
