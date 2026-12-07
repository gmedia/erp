<?php

namespace App\Http\Resources\Hr;

use App\Models\LeaveType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Jenis cuti (T3A-PR3a, #1046). `ulid` adalah kunci URL publik; `id` tetap untuk FK (Rule 10).
 *
 * @property LeaveType $resource
 *
 * @mixin LeaveType
 */
class LeaveTypeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $type = $this->resource;

        return [
            'id' => $type->id,
            'ulid' => $type->ulid,
            'code' => $type->code,
            'name' => $type->name,
            'default_days_per_year' => $type->default_days_per_year,
            'is_paid' => $type->is_paid,
            'requires_attachment' => $type->requires_attachment,
            'carry_over_max_days' => $type->carry_over_max_days,
            'is_active' => $type->is_active,
            'created_at' => $type->created_at?->toIso8601String(),
            'updated_at' => $type->updated_at?->toIso8601String(),
        ];
    }
}
