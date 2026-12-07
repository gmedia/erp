<?php

namespace App\Support\Projects;

use App\Exceptions\ApiErrorException;
use App\Models\AttendanceRecord;
use App\Models\LeaveRequest;
use App\Models\ProjectTimesheet;

/**
 * Pemeriksaan silang timesheet proyek terhadap data HRM (T4C-PR2, #1083). HANYA MEMBACA:
 * tidak pernah menulis ke `attendance_records` maupun `leave_requests`.
 *
 * - Cuti berstatus approved pada tanggal kerja -> 422 `project_timesheet.overlaps_approved_leave`.
 * - Absensi pada tanggal kerja ditautkan (`attendance_record_id`).
 * - Jam timesheet harian melebihi jam absensi (atau tanpa absensi) -> peringatan lunak,
 *   atau 422 bila mode ketat aktif.
 */
class ProjectTimesheetHrmValidator
{
    public const WARNING_NO_ATTENDANCE = 'no_attendance_record';

    public const WARNING_EXCEEDS_ATTENDANCE = 'exceeds_attendance_hours';

    public static function strictMode(?bool $requested): bool
    {
        return (bool) config('projects.timesheet_strict_attendance', false) || $requested === true;
    }

    public static function warningMessage(string $code, string $date): string
    {
        return $code === self::WARNING_NO_ATTENDANCE
            ? __('project_timesheet.no_attendance_record', ['date' => $date])
            : __('project_timesheet.exceeds_attendance_hours', ['date' => $date]);
    }

    /**
     * Jam kerja dari absensi: `work_minutes` bila ada, jika tidak selisih clock-in/out.
     */
    public static function attendanceHours(?AttendanceRecord $record): string
    {
        if ($record === null) {
            return '0.00';
        }

        $minutes = (int) $record->work_minutes;

        if ($minutes <= 0 && $record->clock_in_at !== null && $record->clock_out_at !== null) {
            $minutes = max(0, intdiv($record->clock_out_at->getTimestamp() - $record->clock_in_at->getTimestamp(), 60));
        }

        return bcdiv((string) $minutes, '60', 2);
    }

    /**
     * @param  array<string, string>  $dailyHours  Total jam timesheet per tanggal (Y-m-d => desimal).
     * @return array{records: array<string, AttendanceRecord|null>, warnings: array<string, string>}
     */
    public function inspect(int $employeeId, array $dailyHours, bool $strict): array
    {
        if ($dailyHours === []) {
            return ['records' => [], 'warnings' => []];
        }

        $dates = array_keys($dailyHours);
        sort($dates);

        $this->assertNoApprovedLeave($employeeId, $dates);

        $records = AttendanceRecord::query()
            ->where('employee_id', $employeeId)
            ->whereBetween('attendance_date', [$dates[0], $dates[count($dates) - 1]])
            ->orderBy('id')
            ->get()
            ->keyBy(fn (AttendanceRecord $record): string => $record->attendance_date->toDateString());

        $linked = [];
        $warnings = [];

        foreach ($dailyHours as $date => $hours) {
            $record = $records->get($date);
            $linked[$date] = $record;

            if ($record === null) {
                $warnings[$date] = self::WARNING_NO_ATTENDANCE;
            } elseif (bccomp($hours, self::attendanceHours($record), 2) === 1) {
                $warnings[$date] = self::WARNING_EXCEEDS_ATTENDANCE;
            }
        }

        if ($strict && $warnings !== []) {
            $date = array_key_first($warnings);

            throw $this->strictFailure($warnings[$date], $date);
        }

        return ['records' => $linked, 'warnings' => $warnings];
    }

    /**
     * Menjalankan pemeriksaan HRM untuk seluruh baris timesheet lalu menyimpan tautan absensi dan
     * kode peringatan pada baris (kolom milik timesheet, bukan tabel HRM). Dipanggil di dalam transaksi.
     */
    public function applyToEntries(ProjectTimesheet $timesheet, bool $strict): void
    {
        $entries = $timesheet->entries()->get();
        $daily = [];

        foreach ($entries as $entry) {
            $date = $entry->work_date->toDateString();
            $daily[$date] = bcadd($daily[$date] ?? '0.00', (string) $entry->hours, 2);
        }

        $result = $this->inspect((int) $timesheet->employee_id, $daily, $strict);

        foreach ($entries as $entry) {
            $date = $entry->work_date->toDateString();
            $entry->forceFill([
                'attendance_record_id' => $result['records'][$date]?->id,
                'attendance_warning' => $result['warnings'][$date] ?? null,
            ])->save();
        }
    }

    /**
     * @param  list<string>  $dates
     */
    private function assertNoApprovedLeave(int $employeeId, array $dates): void
    {
        $first = $dates[0];
        $last = $dates[count($dates) - 1];

        $leaves = LeaveRequest::query()
            ->where('employee_id', $employeeId)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('start_date', '<=', $last)
            ->whereDate('end_date', '>=', $first)
            ->get(['start_date', 'end_date']);

        foreach ($dates as $date) {
            foreach ($leaves as $leave) {
                if ($leave->start_date->toDateString() <= $date && $leave->end_date->toDateString() >= $date) {
                    throw ApiErrorException::translated(
                        422,
                        'project_timesheet.overlaps_approved_leave',
                        'project_timesheet.overlaps_approved_leave',
                        ['date' => $date],
                    );
                }
            }
        }
    }

    private function strictFailure(string $code, string $date): ApiErrorException
    {
        $key = $code === self::WARNING_NO_ATTENDANCE
            ? 'project_timesheet.no_attendance_record'
            : 'project_timesheet.exceeds_attendance_hours';

        return new ApiErrorException(422, $key, self::warningMessage($code, $date));
    }
}
