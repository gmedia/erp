<?php

declare(strict_types=1);

namespace App\Services\BusinessHealthCheck;

use App\DTOs\BusinessHealthCheck\BhcWorkforceMetrics;
use App\Models\PayrollRun;
use App\Services\BusinessHealthCheck\Concerns\ScopesBhcQueries;
use App\Support\Accounting\BcMath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Query subledger D5 SDM & Produktivitas (BHC-PR3, #1211): PayrollRun/PayrollItem, AttendanceRecord, OvertimeRequest.
 * String DECIMAL + BCMath (tanpa float). Karyawan dilingkupkan lewat employment aktif (selaras CompanyScopeResolver).
 */
final class BhcWorkforceMetricsQuery
{
    use ScopesBhcQueries;

    private const PAYROLL_STATUSES = [PayrollRun::STATUS_POSTED, PayrollRun::STATUS_PAID];

    public function build(int $companyId, ?int $branchId, string $start, string $end): BhcWorkforceMetrics
    {
        [$runCost, $runCount, $base, $overtimeAmount] = $this->payroll($companyId, $branchId, $start, $end);
        [$expected, $attended] = $this->attendance($companyId, $branchId, $start, $end);

        return new BhcWorkforceMetrics(
            payrollRunCost: $runCost,
            payrollRunCount: $runCount,
            payrollBaseSalary: $base,
            payrollOvertimeAmount: $overtimeAmount,
            attendanceExpectedDays: $expected,
            attendanceAttendedDays: $attended,
            overtimeApprovedHours: $this->overtimeHours($companyId, $branchId, $start, $end),
        );
    }

    /**
     * Run posted/paid pada bulan-bulan periode. Biaya = bruto + BPJS pemberi kerja; gaji pokok & lembur dari item
     * run reguler saja (THR/bonus tidak memengaruhi rasio lembur).
     *
     * @return array{0: string, 1: int, 2: string, 3: string}
     */
    private function payroll(int $companyId, ?int $branchId, string $start, string $end): array
    {
        $first = CarbonImmutable::parse($start);
        $last = CarbonImmutable::parse($end);
        $from = $first->year * 12 + $first->month;
        $to = $last->year * 12 + $last->month;

        $runs = DB::table('payroll_runs as pr')
            ->join('branches as b', 'b.id', '=', 'pr.branch_id')
            ->whereIn('pr.status', self::PAYROLL_STATUSES)
            ->whereRaw('(pr.period_year * 12 + pr.period_month) BETWEEN ? AND ?', [$from, $to]);
        $this->scopeBranch($runs, 'pr', 'b', $companyId, $branchId);

        $row = (clone $runs)
            ->selectRaw('COUNT(*) AS cnt, COALESCE(SUM(pr.total_gross + pr.total_bpjs_employer), 0) AS cost')
            ->first();

        $items = (clone $runs)
            ->join('payroll_items as pi', 'pi.payroll_run_id', '=', 'pr.id')
            ->where('pr.run_type', PayrollRun::TYPE_REGULAR)
            ->selectRaw('COALESCE(SUM(pi.base_salary), 0) AS base, COALESCE(SUM(pi.overtime_amount), 0) AS overtime')
            ->first();

        return [
            BcMath::round((string) $row?->cost, 2),
            (int) $row?->cnt,
            BcMath::round((string) $items?->base, 2),
            BcMath::round((string) $items?->overtime, 2),
        ];
    }

    /**
     * Hari kerja terjadwal = catatan selain libur/cuti; hadir = present, late, half_day.
     *
     * @return array{0: int, 1: int}
     */
    private function attendance(int $companyId, ?int $branchId, string $start, string $end): array
    {
        $query = DB::table('attendance_records as ar')
            ->join('branches as b', 'b.id', '=', 'ar.branch_id')
            ->whereBetween('ar.attendance_date', [$start, $end])
            ->whereNotIn('ar.status', ['holiday', 'leave']);
        $this->scopeBranch($query, 'ar', 'b', $companyId, $branchId);
        $this->scopeCurrentEmployment($query, 'ar.employee_id', $companyId, $branchId);

        $row = $query->selectRaw("COUNT(*) AS expected, COALESCE(SUM(CASE WHEN ar.status IN ('present', 'late', 'half_day') THEN 1 ELSE 0 END), 0) AS attended")->first();

        return [(int) $row?->expected, (int) $row?->attended];
    }

    private function overtimeHours(int $companyId, ?int $branchId, string $start, string $end): string
    {
        $query = DB::table('overtime_requests as ot')
            ->join('branches as b', 'b.id', '=', 'ot.branch_id')
            ->where('ot.status', 'approved')
            ->whereBetween('ot.overtime_date', [$start, $end]);
        $this->scopeBranch($query, 'ot', 'b', $companyId, $branchId);
        $this->scopeCurrentEmployment($query, 'ot.employee_id', $companyId, $branchId);

        $minutes = (string) $query->selectRaw('COALESCE(SUM(ot.duration_minutes), 0) AS minutes')->first()?->minutes;

        return BcMath::round(bcdiv($minutes, '60', 4), 2);
    }
}
