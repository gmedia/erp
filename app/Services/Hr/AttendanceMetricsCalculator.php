<?php

namespace App\Services\Hr;

use App\Exceptions\ApiErrorException;
use App\Models\AttendanceRecord;
use App\Models\WorkShift;
use Illuminate\Support\Carbon;

/**
 * Menghitung metrik absensi harian dari jam masuk/keluar dan shift.
 *
 * Stateless (tanpa properti instans yang berubah) agar aman di Octane.
 *
 * Aturan:
 * - Jadwal shift dipetakan ke tanggal absensi. Shift overnight (mis. 23:00–07:00)
 *   berakhir pada hari berikutnya.
 * - late_minutes        = menit terlambat setelah start + late_grace_minutes.
 * - early_leave_minutes = menit pulang lebih awal sebelum end - early_leave_grace_minutes.
 * - work_minutes        = durasi kerja dikurangi break_minutes (bila durasi melampaui break).
 * - status              = late bila late_minutes > 0, selain itu present.
 */
class AttendanceMetricsCalculator
{
    /**
     * @return array{late_minutes: int, early_leave_minutes: int, work_minutes: int, status: string}
     *
     * @throws ApiErrorException 422 bila clock_out_at < clock_in_at
     */
    public function calculate(Carbon $attendanceDate, WorkShift $shift, ?Carbon $clockInAt, ?Carbon $clockOutAt): array
    {
        if ($clockInAt !== null && $clockOutAt !== null && $clockOutAt->lt($clockInAt)) {
            throw ApiErrorException::translated(
                422,
                'hr.attendance_clock_out_before_in',
                'hr.attendance_clock_out_before_in',
            );
        }

        $scheduledStart = $this->scheduledStart($attendanceDate, $shift);
        $scheduledEnd = $this->scheduledEnd($attendanceDate, $shift);

        $lateMinutes = 0;
        if ($clockInAt !== null) {
            $lateThreshold = $scheduledStart->copy()->addMinutes($shift->late_grace_minutes);
            $lateMinutes = $clockInAt->gt($lateThreshold)
                ? (int) $lateThreshold->diffInMinutes($clockInAt)
                : 0;
        }

        $earlyLeaveMinutes = 0;
        if ($clockOutAt !== null) {
            $earlyThreshold = $scheduledEnd->copy()->subMinutes($shift->early_leave_grace_minutes);
            $earlyLeaveMinutes = $clockOutAt->lt($earlyThreshold)
                ? (int) $clockOutAt->diffInMinutes($earlyThreshold)
                : 0;
        }

        $workMinutes = 0;
        if ($clockInAt !== null && $clockOutAt !== null) {
            $span = (int) $clockInAt->diffInMinutes($clockOutAt);
            $workMinutes = max(0, $span - $shift->break_minutes);
        }

        return [
            'late_minutes' => $lateMinutes,
            'early_leave_minutes' => $earlyLeaveMinutes,
            'work_minutes' => $workMinutes,
            'status' => $lateMinutes > 0 ? AttendanceRecord::STATUS_LATE : AttendanceRecord::STATUS_PRESENT,
        ];
    }

    private function scheduledStart(Carbon $attendanceDate, WorkShift $shift): Carbon
    {
        return $this->atTime($attendanceDate, (string) $shift->start_time);
    }

    private function scheduledEnd(Carbon $attendanceDate, WorkShift $shift): Carbon
    {
        $end = $this->atTime($attendanceDate, (string) $shift->end_time);

        return $shift->is_overnight ? $end->addDay() : $end;
    }

    private function atTime(Carbon $date, string $time): Carbon
    {
        return Carbon::parse($date->format('Y-m-d') . ' ' . $time);
    }
}
