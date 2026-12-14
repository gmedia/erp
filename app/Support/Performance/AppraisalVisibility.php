<?php

namespace App\Support\Performance;

use App\Models\EmployeeAppraisal;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Aturan akses data penilaian kinerja (T6D-PR3, #1393; UU PDP & SoD).
 *
 * Penilaian hanya terlihat oleh: (a) karyawan yang dinilai, (b) reviewer yang ditetapkan pada
 * penilaian tersebut, dan (c) HR ber-izin `performance.appraisal.edit` (kalibrasi/finalisasi).
 * Pengguna lain tidak melihat skor sama sekali (fail-closed: query difilter, bukan hanya disembunyikan UI).
 */
final class AppraisalVisibility
{
    public const HR_PERMISSION = 'performance.appraisal.edit';

    public static function isHr(?User $user): bool
    {
        // Izin dicek lewat employee, selaras dengan middleware `permission:` (CheckPermission).
        return $user?->employee?->hasPermission(self::HR_PERMISSION) === true;
    }

    /**
     * Batasi query penilaian ke baris yang boleh dilihat $user. HR ber-izin melihat seluruh cakupan
     * (perusahaan/cabang sudah difilter di controller).
     *
     * @param  Builder<EmployeeAppraisal>  $query
     */
    public static function applyTo(Builder $query, ?User $user): void
    {
        if ($user === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        if (self::isHr($user)) {
            return;
        }

        $employeeId = $user->employee?->id;

        $query->where(function (Builder $scope) use ($user, $employeeId): void {
            $scope->where('reviewer_user_id', $user->id);

            if ($employeeId !== null) {
                $scope->orWhere('employee_id', $employeeId);
            }
        });
    }

    public static function canView(EmployeeAppraisal $appraisal, ?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if (self::isHr($user)) {
            return true;
        }

        if ((int) $appraisal->reviewer_user_id === (int) $user->id) {
            return true;
        }

        $employeeId = $user->employee?->id;

        return $employeeId !== null && (int) $appraisal->employee_id === (int) $employeeId;
    }
}
