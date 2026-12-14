<?php

namespace App\Actions\ShiftScheduling;

use App\Exceptions\ApiErrorException;
use App\Models\AttendanceRecord;
use App\Models\ShiftSwapRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Setujui atau tolak pengajuan tukar shift (T6D-PR5, #1395).
 *
 * - Transaksi + `lockForUpdate` agar dua keputusan paralel tidak saling menimpa.
 * - Status terminal (approved/rejected/cancelled) tidak bisa diubah lagi.
 * - SoD: pemohon (akun user maupun karyawan) tidak boleh menyetujui/menolak pengajuannya sendiri.
 * - Setujui: shift karyawan pada `work_date` ditukar di `attendance_records` dan dicatat di log audit.
 */
class DecideShiftSwapAction
{
    public function approve(ShiftSwapRequest $swap, User $actor): ShiftSwapRequest
    {
        return $this->decide($swap, $actor, ShiftSwapRequest::STATUS_APPROVED);
    }

    public function reject(ShiftSwapRequest $swap, User $actor): ShiftSwapRequest
    {
        return $this->decide($swap, $actor, ShiftSwapRequest::STATUS_REJECTED);
    }

    private function decide(ShiftSwapRequest $swap, User $actor, string $decision): ShiftSwapRequest
    {
        return DB::transaction(function () use ($swap, $actor, $decision): ShiftSwapRequest {
            $locked = ShiftSwapRequest::query()->whereKey($swap->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== ShiftSwapRequest::STATUS_PENDING) {
                throw ApiErrorException::translated(
                    422,
                    'shift_scheduling.swap_not_pending',
                    'shift_scheduling.swap_not_pending',
                );
            }

            if (in_array((int) $actor->id, $locked->forbidsSelfApprovalUserIds(), true)) {
                throw ApiErrorException::translated(
                    403,
                    'shift_scheduling.swap_self_approval_forbidden',
                    'shift_scheduling.swap_self_approval_forbidden',
                );
            }

            if ($decision === ShiftSwapRequest::STATUS_APPROVED) {
                $this->applySwap($locked);
            }

            // Jejak audit durable: status terminal + decided_by_user_id + decided_at pada baris pengajuan.
            $locked->forceFill([
                'status' => $decision,
                'decided_by_user_id' => $actor->id,
                'decided_at' => now(),
            ])->save();

            return $locked->refresh();
        });
    }

    /**
     * Tukar shift pada `work_date`: baris absensi pemohon diisi shift target dan sebaliknya.
     * Absensi kedua pihak wajib ada (422 bila tidak); tidak membuat baris baru.
     */
    private function applySwap(ShiftSwapRequest $swap): void
    {
        $requesterRecord = AttendanceRecord::query()
            ->where('employee_id', $swap->requester_employee_id)
            ->whereDate('attendance_date', $swap->work_date->toDateString())
            ->lockForUpdate()
            ->first();

        $targetRecord = AttendanceRecord::query()
            ->where('employee_id', $swap->target_employee_id)
            ->whereDate('attendance_date', $swap->work_date->toDateString())
            ->lockForUpdate()
            ->first();

        if ($requesterRecord?->is_locked_by_payroll || $targetRecord?->is_locked_by_payroll) {
            throw ApiErrorException::translated(
                422,
                'shift_scheduling.swap_locked_by_payroll',
                'shift_scheduling.swap_locked_by_payroll',
            );
        }

        // Tanpa absensi kedua pihak tidak ada yang bisa ditukar: tolak 422 (bukan no-op diam-diam).
        if ($requesterRecord === null || $targetRecord === null) {
            throw ApiErrorException::translated(
                422,
                'shift_scheduling.swap_attendance_missing',
                'shift_scheduling.swap_attendance_missing',
            );
        }

        $requesterRecord->forceFill(['work_shift_id' => $swap->target_shift_id])->save();
        $targetRecord->forceFill(['work_shift_id' => $swap->requester_shift_id])->save();
    }
}
