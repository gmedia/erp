<?php

namespace App\Services\Hr;

use App\Exceptions\ApiErrorException;
use App\Models\OvertimeRateConfig;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Kalkulator pengali lembur PP 35/2021 (T3A-PR3b, #1044).
 *
 * Stateless dan murni BCMath: tidak ada cast float, tidak ada konstanta tarif.
 * Semua tarif, tier, dan divisor dibaca dari `overtime_rate_configs`.
 *
 * Aturan:
 * - Durasi dihitung dalam menit (integer). Lewat tengah malam bila `is_overnight`.
 * - Setiap tier menerima porsi jam yang jatuh di dalamnya; porsi pecahan tetap presisi.
 * - Hasil `multiplier_hours` = Σ (jam tier × pengali tier), skala 2 desimal.
 * - Fail-closed: tidak ada konfigurasi aktif untuk tanggal + tipe hari = 422.
 */
class OvertimeMultiplierCalculator
{
    public const MAX_DURATION_MINUTES = 720;

    private const RESULT_SCALE = 2;

    /**
     * @return array{duration_minutes: int, multiplier_hours: string, hourly_divisor: int}
     */
    public function calculate(
        CarbonImmutable $overtimeDate,
        string $startTime,
        string $endTime,
        bool $isOvernight,
        string $dayType,
    ): array {
        $durationMinutes = $this->durationMinutes($startTime, $endTime, $isOvernight);
        $rates = $this->activeRates($overtimeDate, $dayType);

        if ($rates->isEmpty()) {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_rate_not_configured',
                'hr.overtime_rate_not_configured',
            );
        }

        // Akumulasi menit berbobot (menit × pengali) tanpa pembagian di dalam loop,
        // sehingga tidak ada kehilangan presisi per tier.
        $weightedMinutes = '0';
        $coveredMinutes = 0;
        $consumedMinutes = 0;

        foreach ($rates as $rate) {
            $tierStartMinute = ($rate->hour_tier_from - 1) * 60;
            $tierEndMinute = $rate->hour_tier_to === null ? PHP_INT_MAX : $rate->hour_tier_to * 60;
            $segmentStart = max($tierStartMinute, $consumedMinutes);
            $segmentEnd = min($tierEndMinute, $durationMinutes);

            $segmentMinutes = $segmentEnd - $segmentStart;

            if ($segmentMinutes <= 0) {
                continue;
            }

            $weightedMinutes = bcadd(
                $weightedMinutes,
                bcmul((string) $segmentMinutes, (string) $rate->multiplier, 4),
                4,
            );
            $coveredMinutes += $segmentMinutes;
            $consumedMinutes = $segmentEnd;
        }

        // Fail-closed: celah tier (tier awal/tengah/atas hilang) = konfigurasi tidak lengkap.
        if ($coveredMinutes !== $durationMinutes) {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_rate_not_configured',
                'hr.overtime_rate_not_configured',
            );
        }

        // Bagi sekali di akhir, lalu bulatkan half-up (nilai selalu positif) ke skala 2.
        $raw = bcdiv($weightedMinutes, '60', 4);
        $rounded = bcadd($raw, '0.005', self::RESULT_SCALE);

        return [
            'duration_minutes' => $durationMinutes,
            'multiplier_hours' => $rounded,
            'hourly_divisor' => (int) $rates->first()->hourly_divisor,
        ];
    }

    /**
     * Durasi dalam menit. Mendukung lembur lewat tengah malam bila `is_overnight`.
     *
     * @throws ApiErrorException 422 bila durasi <= 0 atau > 720 menit
     */
    public function durationMinutes(string $startTime, string $endTime, bool $isOvernight): int
    {
        $start = $this->toMinutes($startTime);
        $end = $this->toMinutes($endTime);

        $duration = $end - $start;

        if ($isOvernight) {
            $duration += 24 * 60;
        }

        if ($duration <= 0 || $duration > self::MAX_DURATION_MINUTES) {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_invalid_duration',
                'hr.overtime_invalid_duration',
            );
        }

        return $duration;
    }

    /**
     * Lapisan aktif untuk tanggal dan tipe hari, diurutkan per tier.
     *
     * @return Collection<int, OvertimeRateConfig>
     */
    private function activeRates(CarbonImmutable $overtimeDate, string $dayType): Collection
    {
        $date = $overtimeDate->toDateString();

        return OvertimeRateConfig::query()
            ->where('is_active', true)
            ->where('day_type', $dayType)
            ->whereDate('effective_from', '<=', $date)
            ->where(function ($query) use ($date): void {
                $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date);
            })
            ->orderBy('hour_tier_from')
            ->get();
    }

    private function toMinutes(string $time): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        return $hour * 60 + $minute;
    }
}
