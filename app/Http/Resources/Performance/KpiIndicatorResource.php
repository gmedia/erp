<?php

namespace App\Http\Resources\Performance;

use App\Models\KpiIndicator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Indikator KPI (T6D-PR3, #1393). `ulid` adalah kunci URL publik; `id` tetap untuk FK (Rule 10).
 *
 * @property KpiIndicator $resource
 *
 * @mixin KpiIndicator
 */
class KpiIndicatorResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $indicator = $this->resource;

        return [
            'id' => $indicator->id,
            'ulid' => $indicator->ulid,
            'company_id' => $indicator->company_id,
            'code' => $indicator->code,
            'name' => $indicator->name,
            'weight' => $indicator->weight,
            'max_score' => $indicator->max_score,
            'is_active' => $indicator->is_active,
            'created_at' => $indicator->created_at?->toIso8601String(),
            'updated_at' => $indicator->updated_at?->toIso8601String(),
        ];
    }
}
