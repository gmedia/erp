<?php

declare(strict_types=1);

namespace App\Services\BusinessHealthCheck;

use App\DTOs\BusinessHealthCheck\BhcDimensionResult;
use App\DTOs\BusinessHealthCheck\BhcIndicatorResult;
use App\DTOs\BusinessHealthCheck\BhcMetricSnapshot;
use App\Services\BusinessHealthCheck\Concerns\BuildsBhcIndicators;

/**
 * D5 SDM & Produktivitas (BHC-PR3, #1211; bobot dimensi 15%): SDM-01..03, BCMath murni tanpa float.
 */
final class HrDimensionCalculator
{
    use BuildsBhcIndicators;

    public const KEY = 'hr';

    public const DEFAULT_WEIGHT_PCT = '15.00';

    public function calculate(BhcMetricSnapshot $s): BhcDimensionResult
    {
        return BhcDimensionResult::fromIndicators(self::KEY, self::DEFAULT_WEIGHT_PCT, [
            $this->laborCostRatio($s),
            $this->revenuePerEmployee($s),
            $this->attendanceAndOvertime($s),
        ]);
    }

    private function laborCostRatio(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        // Beban gaji buku besar (52100..52130) menjadi acuan; PayrollRun posted/paid dipakai bila jurnal belum ada.
        $cost = bccomp($s->payrollExpense, $s->workforce->payrollRunCost, 2) >= 0 ? $s->payrollExpense : $s->workforce->payrollRunCost;
        $hasCost = bccomp($cost, '0', 2) > 0;
        $hasRevenue = bccomp($s->revenue, '0', 2) > 0;
        if (! $hasCost) {
            return $this->notApplicable('SDM-01', self::KEY, '35.00', 'percent', 'no_labor_cost');
        }
        if (! $hasRevenue) {
            return $this->indicator('SDM-01', self::KEY, '35.00', BhcIndicatorResult::STATUS_CRITICAL, null, 'percent', ['labor_cost' => $cost, 'no_revenue' => true]);
        }

        $pct = $this->ratio($cost, $s->revenue, '100') ?? '0.00';

        return $this->indicator('SDM-01', self::KEY, '35.00', $this->lowerIsBetter($pct, ['15', '25', '35', '50']), $pct, 'percent', ['labor_cost' => $cost]);
    }

    private function revenuePerEmployee(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        if ($s->activeEmployees <= 0) {
            return $this->notApplicable('SDM-02', self::KEY, '35.00', 'currency', 'no_active_employees');
        }

        $headcount = (string) $s->activeEmployees;
        $perEmployee = $this->ratio($s->revenue, $headcount) ?? '0.00';
        if (bccomp($s->revenue, '0', 2) <= 0) {
            return $this->indicator('SDM-02', self::KEY, '35.00', BhcIndicatorResult::STATUS_CRITICAL, $perEmployee, 'currency', ['active_employees' => $s->activeEmployees]);
        }

        $meta = ['active_employees' => $s->activeEmployees, 'previous_revenue_per_employee' => null, 'growth_pct' => null];
        if (! $s->hasComparison || bccomp($s->comparisonRevenue, '0', 2) <= 0) {
            return $this->indicator('SDM-02', self::KEY, '35.00', BhcIndicatorResult::STATUS_HEALTHY, $perEmployee, 'currency', $meta);
        }

        // Jumlah karyawan historis tidak disimpan per periode: pembanding memakai headcount aktif saat ini.
        $previous = $this->ratio($s->comparisonRevenue, $headcount) ?? '0.00';
        $growth = $this->ratio(bcsub($perEmployee, $previous, 2), $previous, '100') ?? '0.00';
        $meta['previous_revenue_per_employee'] = $previous;
        $meta['growth_pct'] = $growth;

        return $this->indicator('SDM-02', self::KEY, '35.00', $this->higherIsBetter($growth, ['5', '-5', '-15', '-30']), $perEmployee, 'currency', $meta);
    }

    private function attendanceAndOvertime(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        $w = $s->workforce;
        $hasAttendance = $w->attendanceExpectedDays > 0;
        $hasPayroll = bccomp($w->payrollBaseSalary, '0', 2) > 0;
        if (! $hasAttendance && ! $hasPayroll) {
            return $this->notApplicable('SDM-03', self::KEY, '30.00', 'percent', 'no_attendance_or_payroll');
        }

        $status = null;
        $raw = null;
        $meta = ['overtime_approved_hours' => $w->overtimeApprovedHours];
        if ($hasAttendance) {
            $attendancePct = $this->ratio((string) $w->attendanceAttendedDays, (string) $w->attendanceExpectedDays, '100') ?? '0.00';
            $status = $this->higherIsBetter($attendancePct, ['98', '95', '90', '80']);
            $raw = $attendancePct;
            $meta['attendance_pct'] = $attendancePct;
        }
        if ($hasPayroll) {
            $overtimePct = $this->ratio($w->payrollOvertimeAmount, $w->payrollBaseSalary, '100') ?? '0.00';
            $overtimeStatus = $this->lowerIsBetter($overtimePct, ['5', '15', '25', '40']);
            $status = $status === null ? $overtimeStatus : $this->worseOf($status, $overtimeStatus);
            $raw ??= $overtimePct;
            $meta['overtime_pct'] = $overtimePct;
        }

        return $this->indicator('SDM-03', self::KEY, '30.00', (string) $status, $raw, 'percent', $meta);
    }
}
