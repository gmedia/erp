<?php

declare(strict_types=1);

namespace App\DTOs\BusinessHealthCheck;

/**
 * Metrik SDM D5 (BHC-PR3, #1211): biaya penggajian, kehadiran, dan lembur. Nilai uang string desimal skala 2.
 */
final readonly class BhcWorkforceMetrics
{
    public function __construct(
        /** Biaya PayrollRun berstatus posted/paid pada periode (bruto + BPJS pemberi kerja). */
        public string $payrollRunCost = '0.00',
        public int $payrollRunCount = 0,
        /** Gaji pokok dan lembur dari PayrollItem run reguler posted/paid pada periode. */
        public string $payrollBaseSalary = '0.00',
        public string $payrollOvertimeAmount = '0.00',
        public int $attendanceExpectedDays = 0,
        public int $attendanceAttendedDays = 0,
        public string $overtimeApprovedHours = '0.00',
    ) {}
}
