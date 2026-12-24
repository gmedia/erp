<?php

namespace App\Http\Resources\PermissionPresets;

use App\Models\Permission;
use App\Models\PermissionPreset;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `ulid` adalah kunci URL publik; `id` dipakai payload `preset_id` (Rule 10).
 *
 * @property PermissionPreset $resource
 *
 * @mixin PermissionPreset
 */
class PermissionPresetResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $preset = $this->resource;
        $permissions = $preset->permissions->sortBy('name')->values();

        return [
            'id' => $preset->id,
            'ulid' => $preset->ulid,
            'company_id' => $preset->company_id,
            'code' => $preset->code,
            'name' => $preset->name,
            'description' => $preset->description,
            'is_system' => $preset->is_system,
            'permission_count' => $permissions->count(),
            'permissions' => $permissions->map(fn (Permission $permission): array => $permission->only(['id', 'name', 'display_name']))->all(),
            'created_at' => $preset->created_at?->toIso8601String(),
            'updated_at' => $preset->updated_at?->toIso8601String(),
        ];
    }
}
