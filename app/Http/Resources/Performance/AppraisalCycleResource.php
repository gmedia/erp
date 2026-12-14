<?php

namespace App\Http\Resources\Performance;

use App\Models\AppraisalCycle;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Siklus penilaian kinerja (T6D-PR3, #1393). `ulid` adalah kunci URL publik; `id` tetap untuk FK (Rule 10).
 *
 * @property AppraisalCycle $resource
 *
 * @mixin AppraisalCycle
 */
class AppraisalCycleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $cycle = $this->resource;

        return [
            'id' => $cycle->id,
            'ulid' => $cycle->ulid,
            'company_id' => $cycle->company_id,
            'branch_id' => $cycle->branch_id,
            'name' => $cycle->name,
            'period_start' => $cycle->period_start->toDateString(),
            'period_end' => $cycle->period_end->toDateString(),
            'status' => $cycle->status,
            'closed_at' => $cycle->closed_at?->toIso8601String(),
            'created_at' => $cycle->created_at?->toIso8601String(),
            'updated_at' => $cycle->updated_at?->toIso8601String(),
        ];
    }
}
