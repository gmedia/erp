<?php

namespace App\Http\Resources\Projects;

use App\Models\ProjectMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Anggota proyek (T4C-PR1, #1073). Pemanggil WAJIB eager-load relasi `employee`.
 *
 * @property ProjectMember $resource
 *
 * @mixin ProjectMember
 */
class ProjectMemberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $member = $this->resource;

        return [
            'id' => $member->id,
            'ulid' => $member->ulid,
            'project_id' => $member->project_id,
            'employee' => $member->employee?->only(['id', 'name']),
            'role' => $member->role,
            'hourly_cost_rate' => $member->hourly_cost_rate,
            'hourly_bill_rate' => $member->hourly_bill_rate,
            'is_active' => (bool) $member->is_active,
            'created_at' => $member->created_at?->toIso8601String(),
            'updated_at' => $member->updated_at?->toIso8601String(),
        ];
    }
}
