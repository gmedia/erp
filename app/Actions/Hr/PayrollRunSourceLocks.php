<?php

namespace App\Actions\Hr;

use App\Models\AttendanceRecord;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use Carbon\CarbonImmutable;

/**
 * Mengunci dan membuka `is_locked_by_payroll` pada absensi dan lembur sumber payroll regular
 * (T3A-PR5a, #1055). Hanya run `regular` yang mengonsumsi absensi, lembur, dan cuti.
 *
 * Wajib dipanggil di dalam transaksi DB yang sudah mengunci baris payroll run.
 */
class PayrollRunSourceLocks
{
    /**
     * @param  list<int>  $employeeIds
     */
    public function lock(PayrollRun $run, array $employeeIds): void
    {
        $this->setLock($run, $employeeIds, true);
    }

    /**
     * Buka kunci untuk karyawan yang sudah masuk item run ini.
     */
    public function unlock(PayrollRun $run): void
    {
        /** @var list<int> $employeeIds */
        $employeeIds = $run->items()->pluck('employee_id')->map(fn ($id): int => (int) $id)->all();

        $this->setLock($run, $employeeIds, false);
    }

    /**
     * @param  list<int>  $employeeIds
     */
    private function setLock(PayrollRun $run, array $employeeIds, bool $locked): void
    {
        if ($run->run_type !== PayrollRun::TYPE_REGULAR || $employeeIds === []) {
            return;
        }

        $start = CarbonImmutable::create($run->period_year, $run->period_month, 1)->startOfDay();
        $range = [$start->toDateString(), $start->endOfMonth()->toDateString()];

        AttendanceRecord::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('attendance_date', $range)
            ->update(['is_locked_by_payroll' => $locked]);

        $overtime = OvertimeRequest::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('overtime_date', $range);

        if ($locked) {
            $overtime->where('status', OvertimeRequest::STATUS_APPROVED);
        }

        $overtime->update(['is_locked_by_payroll' => $locked]);
    }
}
