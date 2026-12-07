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
    /** Batas placeholder per query agar aman dari limit 65.535 parameter MariaDB. */
    private const CHUNK_SIZE = 1000;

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

        $this->unlockLeaves($run, $employeeIds, $range);
    }

    /**
     * Cuti lintas bulan yang masih tumpang tindih dengan run reguler lain (terhitung, cabang sama) yang memuat
     * item karyawan tersebut tetap terkunci karena sudah dibayar di run lain.
     *
     * @param  list<int>  $employeeIds
     * @param  array{0: string, 1: string}  $range
     */
    private function unlockLeaves(PayrollRun $run, array $employeeIds, array $range): void
    {
        $leaves = LeaveRequest::query()
            ->where('branch_id', $run->branch_id)
            ->whereIn('employee_id', $employeeIds)
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereHas('leaveType', fn ($query) => $query->where('is_paid', false))
            ->whereDate('start_date', '<=', $range[1])
            ->whereDate('end_date', '>=', $range[0])
            ->where('is_locked_by_payroll', true)
            ->get(['id', 'employee_id', 'start_date', 'end_date']);

        if ($leaves->isEmpty()) {
            return;
        }

        // Batasi ke rentang tahun cuti agar tetap cepat pada retensi 10 tahun (UU KUP).
        $minYear = (int) $leaves->min(fn (LeaveRequest $leave): int => (int) $leave->start_date->format('Y'));
        $maxYear = (int) $leaves->max(fn (LeaveRequest $leave): int => (int) $leave->end_date->format('Y'));

        $otherRuns = PayrollRun::query()
            ->where('branch_id', $run->branch_id)
            ->where('run_type', PayrollRun::TYPE_REGULAR)
            ->whereBetween('period_year', [$minYear, $maxYear])
            ->whereKeyNot($run->id)
            ->whereIn('status', PayrollRun::COUNTED_STATUSES)
            ->whereHas('items', fn ($query) => $query->whereIn('employee_id', $employeeIds))
            ->with(['items' => fn ($query) => $query->whereIn('employee_id', $employeeIds)->select(['id', 'payroll_run_id', 'employee_id'])])
            ->get(['id', 'period_year', 'period_month']);

        $releasable = $leaves->filter(function (LeaveRequest $leave) use ($otherRuns): bool {
            foreach ($otherRuns as $other) {
                $start = CarbonImmutable::create($other->period_year, $other->period_month, 1)->startOfDay();
                $overlaps = $leave->start_date->toDateString() <= $start->endOfMonth()->toDateString()
                    && $leave->end_date->toDateString() >= $start->toDateString();

                if ($overlaps && $other->items->contains('employee_id', $leave->employee_id)) {
                    return false;
                }
            }

            return true;
        });

        foreach (array_chunk($releasable->pluck('id')->all(), self::CHUNK_SIZE) as $chunk) {
            LeaveRequest::query()->whereIn('id', $chunk)->update(['is_locked_by_payroll' => false]);
        }
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<int>  $ids
     */
    private function flag(Builder $query, PayrollRun $run, array $ids, bool $locked): void
    {
        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            (clone $query)->where('branch_id', $run->branch_id)
                ->whereIn('id', $chunk)
                ->update(['is_locked_by_payroll' => $locked]);
        }
    }
}
