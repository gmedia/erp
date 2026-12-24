<?php

namespace App\Actions\PermissionPresets;

use App\Models\PermissionPreset;
use Illuminate\Support\Facades\DB;

/**
 * Menyimpan paket izin beserta isinya. Karyawan yang pernah menerima paket ini tidak ikut berubah.
 */
class SavePermissionPresetAction
{
    /**
     * @param  array{code: string, name: string, description?: string|null, permissions: list<int|string>}  $data
     */
    public function execute(PermissionPreset $preset, array $data): PermissionPreset
    {
        return DB::transaction(function () use ($preset, $data): PermissionPreset {
            $event = $preset->exists ? 'updated' : 'created';

            $preset->fill([
                'code' => $data['code'],
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
            ])->save();

            $changes = $preset->permissions()->sync(array_map(intval(...), $data['permissions']));

            activity('permission_preset')
                ->performedOn($preset)
                ->withProperties([
                    'code' => $preset->code,
                    'name' => $preset->name,
                    'added' => array_values($changes['attached']),
                    'removed' => array_values($changes['detached']),
                ])
                ->log("permission_preset.{$event}");

            return $preset->load('permissions');
        });
    }
}
