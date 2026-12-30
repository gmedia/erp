<?php

namespace App\Services\Hr;

use App\Models\Employment;
use App\Support\Accounting\BcMath;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Besaran THR Keagamaan menurut masa kerja (Permenaker 6/2016, #2244).
 *
 * - 12 bulan atau lebih: satu bulan upah. 1-11 bulan: masa kerja / 12 x satu bulan upah. Di bawah 1 bulan: nol.
 * - Masa kerja dihitung dalam bulan penuh, terus menerus sampai hari raya. Penempatan yang bersambung (mutasi,
 *   perpanjangan kontrak) digabung; jeda kerja memulai hitungan baru.
 * - Pasal 7: hubungan kerja yang berakhir sebelum hari raya tetap berhak bila berakhir dalam 30 hari sebelumnya,
 *   kecuali kontrak (`employment_type` = contract). Jenis yang tidak tercatat diperlakukan sebagai karyawan tetap.
 */
class ThrEntitlement
{
    public const FULL_SERVICE_MONTHS = 12;

    private const TERMINATION_GRACE_DAYS = 30;

    private const CONTRACT = 'contract';

    /**
     * Bulan masa kerja yang menjadi dasar THR, 0 sampai 12.
     */
    public function serviceMonths(Employment $employment, CarbonInterface $holiday): int
    {
        $holiday = $this->day($holiday);
        $until = $holiday;
        $termination = $employment->termination_date;

        if ($termination !== null && $this->day($termination)->lessThan($holiday)) {
            $until = $this->day($termination);

            if ($employment->employment_type === self::CONTRACT
                || $until->lessThan($holiday->subDays(self::TERMINATION_GRACE_DAYS))) {
                return 0;
            }
        }

        $start = $this->continuousServiceStart($employment);

        if ($start->greaterThan($until)) {
            return 0;
        }

        $diff = $start->toDateTimeImmutable()->diff($until->toDateTimeImmutable());

        return min(self::FULL_SERVICE_MONTHS, $diff->y * 12 + $diff->m);
    }

    public function amount(string $monthlyWage, int $serviceMonths): string
    {
        if ($serviceMonths >= self::FULL_SERVICE_MONTHS) {
            return PayrollAmounts::money($monthlyWage);
        }

        return BcMath::round(
            bcdiv(bcmul($monthlyWage, (string) $serviceMonths, 6), (string) self::FULL_SERVICE_MONTHS, 6),
            PayrollAmounts::SCALE,
        );
    }

    private function continuousServiceStart(Employment $employment): CarbonImmutable
    {
        $start = $this->day($employment->hire_date);

        $previous = Employment::query()
            ->where('employee_id', $employment->employee_id)
            ->whereKeyNot($employment->getKey())
            ->whereDate('hire_date', '<', $start->toDateString())
            ->orderByDesc('hire_date')
            ->orderByDesc('id')
            ->get(['id', 'hire_date', 'termination_date']);

        foreach ($previous as $row) {
            $endsAt = $row->termination_date;

            if ($endsAt === null || $this->day($endsAt)->greaterThanOrEqualTo($start->subDay())) {
                $start = $this->day($row->hire_date);
            }
        }

        return $start;
    }

    private function day(CarbonInterface $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date->toDateString())->startOfDay();
    }
}
