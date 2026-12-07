<?php

namespace App\Actions\Hr;

use App\Models\AttendanceRecord;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Mengunci dan membuka `is_locked_by_payroll` pada absensi, lembur, dan cuti tanpa gaji sumber payroll
 * regular (T3A-PR5a, #1055). Hanya run `regular` yang mengonsumsi absensi, lembur, dan cuti.
 *
 * - Kunci hanya dipasang pada ID baris yang PERSIS dikonsumsi kalkulasi (baris itu sudah di-`lockForUpdate()`
 *   di transaksi yang sama), sehingga tidak ada baris yang terkunci tanpa dibayar (TOCTOU).
 * - Seluruh operasi dibatasi ke `branch_id` run agar tidak menyentuh data cabang lain.
 *
 * Wajib dipanggil di dalam transaksi DB yang sudah mengunci baris payroll run.
 */
class PayrollRunSourceLocks
{
    /**
     * @param  array{attendance: list<int>, overtime: list<int>, leave: list<int>}  $sources
     */
    public function lock(PayrollRun $run, array $sources): void
    {
        if ($run->run_type !== PayrollRun::TYPE_REGULAR) {
            return;
        }

        $this->flag(AttendanceRecord::query(), $run, $sources['attendance'], true);
        $this->flag(OvertimeRequest::query(), $run, $sources['overtime'], true);
        $this->flag(LeaveRequest::query(), $run, $sources['leave'], true);
    }

    /**
     * Buka kunci untuk karyawan yang sudah masuk item run ini (hanya pada cabang run).
     */
    public function unlock(PayrollRun $run): void
    {
        if ($run->run_type !== PayrollRun::TYPE_REGULAR) {
            return;
        }

        /** @var list<int> $employeeIds */
        $employeeIds = $run->items()->pluck('employee_id')->map(fn ($id): int => (int) $id)->all();

        if ($employeeIds === []) {
            return;
        }

        $start = CarbonImmutable::create($run->period_year, $run->period_month, 1)->startOfDay();
        $end = $start->endOfMonth();
        $range = [$start->toDateString(), $end->toDateString()];

        AttendanceRecord::query()
            ->where('branch_id', $run->branch_id)
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('attendance_date', $range)
            ->where('is_locked_by_payroll', true)
            ->update(['is_locked_by_payroll' => false]);

        OvertimeRequest::query()
            ->where('branch_id', $run->branch_id)
            ->whereIn('employee_id', $employeeIds)
            ->whereBetween('overtime_date', $range)
            ->where('is_locked_by_payroll', true)
            ->update(['is_locked_by_payroll' => false]);

        LeaveRequest::query()
            ->where('branch_id', $run->branch_id)
            ->whereIn('employee_id', $employeeIds)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereHas('leaveType', fn ($query) => $query->where('is_paid', false))
            ->whereDate('start_date', '<=', $range[1])
            ->whereDate('end_date', '>=', $range[0])
            ->where('is_locked_by_payroll', true)
            ->update(['is_locked_by_payroll' => false]);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<int>  $ids
     */
    private function flag(Builder $query, PayrollRun $run, array $ids, bool $locked): void
    {
        if ($ids === []) {
            return;
        }

        $query->where('branch_id', $run->branch_id)
            ->whereIn('id', $ids)
            ->update(['is_locked_by_payroll' => $locked]);
    }
}
