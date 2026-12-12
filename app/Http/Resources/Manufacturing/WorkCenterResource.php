<?php

namespace App\Http\Resources\Manufacturing;

use App\Models\WorkCenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Master Work Center (Track 6B, T6B-PR1, #1332). Pemanggil WAJIB eager-load {@see WorkCenter::RESOURCE_RELATIONS}.
 *
 * @property WorkCenter $resource
 *
 * @mixin WorkCenter
 */
class WorkCenterResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $workCenter = $this->resource;

        return [
            'id' => $workCenter->id,
            'ulid' => $workCenter->ulid,
            'company_id' => $workCenter->company_id,
            'branch_id' => $workCenter->branch_id,
            'branch' => $workCenter->branch?->only(['id', 'name']),
            'code' => $workCenter->code,
            'name' => $workCenter->name,
            'description' => $workCenter->description,
            'capacity_hours_per_day' => $workCenter->capacity_hours_per_day,
            'working_days_per_week' => $workCenter->working_days_per_week,
            'efficiency_pct' => $workCenter->efficiency_pct,
            'setup_rate_per_hour' => $workCenter->setup_rate_per_hour,
            'run_rate_per_hour' => $workCenter->run_rate_per_hour,
            'overhead_rate_per_hour' => $workCenter->overhead_rate_per_hour,
            'is_active' => $workCenter->is_active,
            'created_at' => $workCenter->created_at?->toIso8601String(),
            'updated_at' => $workCenter->updated_at?->toIso8601String(),
        ];
    }
}
