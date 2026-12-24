<?php

namespace App\Actions\PermissionPresets;

use App\Actions\Employees\SyncEmployeePermissionsAction;
use App\Exceptions\ApiErrorException;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\PermissionPreset;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Menyalin isi paket izin ke `employee_permission` (#2039).
 *
 * Pelaku hanya boleh memberikan izin yang ia miliki sendiri. Izin yang sudah dipegang karyawan bukan pemberian baru,
 * jadi tidak diperiksa; mencabut izin mengikuti aturan simpan izin karyawan yang sudah ada.
 */
class ApplyPermissionPresetAction
{
    public const MODE_MERGE = 'merge';

    public const MODE_REPLACE = 'replace';

    private const LISTED_PERMISSIONS = 5;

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
            $this->ensureActorHolds($actor, $added);

            $final = $mode === self::MODE_REPLACE ? $offered : [...$current, ...$added];
            $removed = array_values(array_diff($current, $final));
            sort($final);

            $context = [
                'permission_preset_id' => $preset->id,
                'permission_preset_code' => $preset->code,
                'mode' => $mode,
            ];

            $this->syncPermissions->execute($employee, $final, $context);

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

    /**
     * @param  list<int>  $permissionIds
     */
    private function ensureActorHolds(User $actor, array $permissionIds): void
    {
        $held = $actor->employee !== null ? $this->permissionIds($actor->employee) : [];
        $missing = array_diff($permissionIds, $held);

        if ($missing === []) {
            return;
        }

        $names = Permission::query()->whereKey($missing)->orderBy('name')->limit(self::LISTED_PERMISSIONS)->pluck('display_name');

        throw ApiErrorException::translated(
            403,
            'permission_preset.escalation_forbidden',
            'permission_presets.escalation_forbidden',
            ['count' => (string) count($missing), 'permissions' => $names->implode(', ') . (count($missing) > $names->count() ? ', …' : '')],
        );
    }
}
