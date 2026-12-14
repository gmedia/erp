<?php

namespace App\Actions\ShiftScheduling;

use App\Models\OvertimeRule;

/**
 * Hitung lembur berdasarkan aturan pengali (T6D-PR5, #1395). Murni BCMath: tanpa cast float.
 *
 * Aturan:
 * - Menit lembur di bawah `min_minutes` dianggap nol (tidak dibayar).
 * - Pengali dipilih dari tipe hari: `holiday` > `weekend` > `weekday`.
 * - Jam lembur = menit / 60, dihitung dengan presisi 4 lalu dibulatkan half-up ke 2 desimal.
 * - Aturan shift lebih spesifik didahulukan; bila tidak ada, dipakai aturan default perusahaan
 *   (`work_shift_id` null). Tidak ada aturan aktif = 0 (tanpa lembur terbayar, fail-safe).
 */
class ComputeOvertimeAction
{
    public const DAY_WEEKDAY = 'weekday';

    public const DAY_WEEKEND = 'weekend';

    public const DAY_HOLIDAY = 'holiday';

    private const HOUR_SCALE = 2;

    /**
     * @return array{
     *     overtime_minutes: int,
     *     billable_minutes: int,
     *     multiplier: string,
     *     overtime_hours: string,
     *     payable_units: string,
     *     rule_id: int|null
     * }
     */
    public function execute(int $companyId, ?int $workShiftId, int $overtimeMinutes, string $dayType): array
    {
        $rule = $this->resolveRule($companyId, $workShiftId);

        $multiplier = $this->multiplierFor($rule, $dayType);
        $minMinutes = $rule === null ? 0 : (int) $rule->min_minutes;

        // Di bawah ambang minimum tidak dihitung sama sekali (bukan dibulatkan).
        $billableMinutes = $overtimeMinutes >= $minMinutes ? max($overtimeMinutes, 0) : 0;

        // Jam = menit / 60 (4 desimal), lalu half-up ke 2 desimal. Hanya string BCMath.
        $hours = bcdiv((string) $billableMinutes, '60', 4);
        $hoursRounded = bcadd($hours, '0.005', self::HOUR_SCALE);

        // Nilai pembayaran = jam (presisi penuh 4) x pengali, dibulatkan half-up ke 2 desimal di output.
        $payable = bcmul($hours, $multiplier, 4);
        $payableRounded = bcadd($payable, '0.005', self::HOUR_SCALE);

        return [
            'overtime_minutes' => max($overtimeMinutes, 0),
            'billable_minutes' => $billableMinutes,
            'multiplier' => $multiplier,
            'overtime_hours' => $hoursRounded,
            'payable_units' => $payableRounded,
            'rule_id' => $rule?->id,
        ];
    }

    private function resolveRule(int $companyId, ?int $workShiftId): ?OvertimeRule
    {
        $query = OvertimeRule::query()
            ->where('company_id', $companyId)
            ->where('is_active', true);

        if ($workShiftId !== null) {
            $specific = (clone $query)->where('work_shift_id', $workShiftId)->first();

            if ($specific !== null) {
                return $specific;
            }
        }

        return $query->whereNull('work_shift_id')->first();
    }

    private function multiplierFor(?OvertimeRule $rule, string $dayType): string
    {
        if ($rule === null) {
            return '0';
        }

        return match ($dayType) {
            self::DAY_HOLIDAY => (string) $rule->holiday_multiplier,
            self::DAY_WEEKEND => (string) $rule->weekend_multiplier,
            default => (string) $rule->weekday_multiplier,
        };
    }
}
