<?php

namespace App\Actions\Hr;

use App\Exceptions\ApiErrorException;
use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\WorkShift;
use App\Services\Hr\AttendanceMetricsCalculator;
use Illuminate\Support\Carbon;

/**
 * Menyusun atribut absensi siap simpan: menghitung metrik dari shift bila ada jam masuk,
 * dan mempertahankan status manual untuk kondisi non-hadir (absent/leave/holiday/half_day).
 */
class AttendanceRecordPayload
{
    public function __construct(private readonly AttendanceMetricsCalculator $calculator) {}

    /**
     * @param  array<string, mixed>  $data  atribut tervalidasi (employee_id, attendance_date, ...)
     * @return array<string, mixed>
     *
     * @throws ApiErrorException 422 bila clock_out_at < clock_in_at
     */
    public function build(array $data): array
    {
        $clockInAt = isset($data['clock_in_at']) ? Carbon::parse($data['clock_in_at']) : null;
        $clockOutAt = isset($data['clock_out_at']) ? Carbon::parse($data['clock_out_at']) : null;

        $attributes = [
            'clock_in_at' => $clockInAt,
            'clock_out_at' => $clockOutAt,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'work_minutes' => 0,
            'status' => $data['status'] ?? AttendanceRecord::STATUS_PRESENT,
        ];

        $shift = isset($data['work_shift_id']) ? WorkShift::query()->find($data['work_shift_id']) : null;

        if ($shift !== null) {
            $metrics = $this->calculator->calculate(
                Carbon::parse($data['attendance_date']),
                $shift,
                $clockInAt,
                $clockOutAt,
            );

            $attributes['late_minutes'] = $metrics['late_minutes'];
            $attributes['early_leave_minutes'] = $metrics['early_leave_minutes'];
            $attributes['work_minutes'] = $metrics['work_minutes'];

            if (! in_array($attributes['status'], [
                AttendanceRecord::STATUS_ABSENT,
                AttendanceRecord::STATUS_LEAVE,
                AttendanceRecord::STATUS_HOLIDAY,
                AttendanceRecord::STATUS_HALF_DAY,
            ], true)) {
                $attributes['status'] = $metrics['status'];
            }
        } elseif ($clockInAt !== null && $clockOutAt !== null) {
            if ($clockOutAt->lt($clockInAt)) {
                throw ApiErrorException::translated(422, 'hr.attendance_clock_out_before_in', 'hr.attendance_clock_out_before_in');
            }

            // Tanpa shift: durasi kerja = selisih jam masuk-pulang (bukan 0).
            $attributes['work_minutes'] = (int) $clockInAt->diffInMinutes($clockOutAt);
        }

        // Kolom NOT NULL ber-default: `null` eksplisit dari klien dibuang agar default DB berlaku.
        foreach (['source', 'is_national', 'is_cuti_bersama'] as $column) {
            if (array_key_exists($column, $data) && $data[$column] === null) {
                unset($data[$column]);
            }
        }

        if (isset($data['branch_id']) && ! isset($data['company_id'])) {
            $data['company_id'] = Branch::query()->whereKey($data['branch_id'])->value('company_id');
        }

        return array_merge($data, $attributes);
    }
}
