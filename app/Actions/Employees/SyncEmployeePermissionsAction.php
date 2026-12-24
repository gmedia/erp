<?php

namespace App\Actions\Employees;

use App\Actions\SecurityLogs\RecordSecurityLogAction;
use App\Exceptions\ApiErrorException;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Mengganti seluruh izin karyawan; dipakai tombol simpan izin dan penerapan paket izin.
 *
 * Aturan pelaku (#2047):
 * - Menambah: hanya izin yang ia miliki sendiri, selain itu 403 dan tidak ada yang tersimpan.
 * - Mempertahankan: izin yang sudah dipegang karyawan bukan pemberian baru, jadi tidak diperiksa. Tanpa ini, admin
 *   tidak bisa mengubah izin lain milik rekan yang aksesnya lebih tinggi.
 * - Mencabut: selalu boleh, termasuk izin yang tidak ia miliki, karena tidak menambah akses siapa pun dan diperlukan
 *   saat karyawan keluar. Akibatnya ia tidak bisa memberikan izin itu kembali.
 */
class SyncEmployeePermissionsAction
{
    private const LISTED_PERMISSIONS = 5;

    /**
     * Sync permissions for the given employee.
     *
     * @param  array<int|string>  $permissionIds
     * @param  array<string, mixed>  $context  Keterangan tambahan untuk log keamanan, mis. paket izin asal perubahan.
     * @param  User|null  $actor  Wajib diisi untuk perubahan dari pengguna; null (tanpa pemeriksaan) hanya untuk proses sistem.
     */
    public function execute(Employee $employee, array $permissionIds, array $context = [], ?User $actor = null): void
    {
        DB::transaction(function () use ($employee, $permissionIds, $context, $actor) {
            // Dikunci sebelum dibaca: izin yang baru saja dicabut pengguna lain tidak boleh dianggap masih dipegang.
            Employee::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();

            $before = $this->normalizeIds($employee->permissions()->pluck('permissions.id')->all());
            $after = $this->normalizeIds($permissionIds);
            $added = array_values(array_diff($after, $before));

            if ($actor !== null) {
                $this->ensureActorHolds($actor, $added);
            }

            // sync() expects an array of IDs.
            // It handles attaching/detaching automatically inside a transaction (handled by Eloquent's sync).
            $employee->permissions()->sync($after);

            if ($before === $after) {
                return;
            }

            app(RecordSecurityLogAction::class)->execute(
                SecurityLog::EVENT_ROLE_CHANGED,
                userId: $employee->user_id,
                metadata: [
                    ...$context,
                    'employee_id' => $employee->id,
                    'added' => $added,
                    'removed' => array_values(array_diff($before, $after)),
                ],
                request: request(),
            );
        });
    }

    /**
     * @param  array<int|string>  $ids
     * @return list<int>
     */
    private function normalizeIds(array $ids): array
    {
        $ids = array_unique(array_map(intval(...), $ids));
        sort($ids);

        return $ids;
    }

    /**
     * @param  list<int>  $permissionIds
     */
    private function ensureActorHolds(User $actor, array $permissionIds): void
    {
        $held = $actor->employee?->permissions()->pluck('permissions.id')->all() ?? [];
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
