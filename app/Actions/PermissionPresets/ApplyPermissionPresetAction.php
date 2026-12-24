<?php

namespace App\Actions\PermissionPresets;

use App\Actions\Employees\SyncEmployeePermissionsAction;
use App\Exceptions\ApiErrorException;
use App\Models\Employee;
use App\Models\PermissionPreset;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Menyalin isi paket izin ke `employee_permission` (#2039).
 *
 * Batas izin yang boleh diberikan pelaku diperiksa di `SyncEmployeePermissionsAction`, sama dengan simpan izin karyawan.
 */
class ApplyPermissionPresetAction
{
    public const MODE_MERGE = 'merge';

    public const MODE_REPLACE = 'replace';

    public function __construct(private readonly SyncEmployeePermissionsAction $syncPermissions) {}

    /**
     * @return array{permission_ids: list<int>, added_count: int, removed_count: int}
     */
    public function execute(Employee $employee, PermissionPreset $preset, string $mode, User $actor): array
    {
        return DB::transaction(function () use ($employee, $preset, $mode, $actor): array {
            // `employee_permission` tidak punya indeks unik: dua penerapan bersamaan bisa menggandakan baris izin.
            Employee::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();

            $current = $this->permissionIds($employee);
            $offered = $this->permissionIds($preset);

            // Mode replace dengan paket kosong akan mencabut semua izin karyawan.
            if ($offered === []) {
                throw ApiErrorException::translated(422, 'permission_preset.empty', 'permission_presets.empty');
            }

            $added = array_values(array_diff($offered, $current));
            $final = $mode === self::MODE_REPLACE ? $offered : [...$current, ...$added];
            $removed = array_values(array_diff($current, $final));
            sort($final);

            $context = [
                'permission_preset_id' => $preset->id,
                'permission_preset_code' => $preset->code,
                'mode' => $mode,
            ];

            $this->syncPermissions->execute($employee, $final, $context, $actor);

            // Log keamanan mencatat karyawan yang izinnya berubah; log aktivitas mencatat siapa yang mengubahnya.
            if ($added !== [] || $removed !== []) {
                activity('permission_preset')
                    ->performedOn($employee)
                    ->causedBy($actor)
                    ->withProperties([...$context, 'added' => $added, 'removed' => $removed])
                    ->log('permission_preset.applied');
            }

            return [
                'permission_ids' => $final,
                'added_count' => count($added),
                'removed_count' => count($removed),
            ];
        });
    }

    /**
     * @return list<int>
     */
    private function permissionIds(Employee|PermissionPreset $owner): array
    {
        return array_values($owner->permissions()->distinct()->pluck('permissions.id')->map(intval(...))->all());
    }
}
