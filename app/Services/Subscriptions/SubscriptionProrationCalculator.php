<?php

namespace App\Services\Subscriptions;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Kalkulator prorata harian langganan (T4A-PR2a, #1079). Seluruh uang memakai BCMath (string), tanpa cast float.
 *
 * - Jumlah hari siklus dihitung inklusif lewat `DateTimeImmutable::diff()->days` (selisih kalender nyata,
 *   sehingga 29 Feb tahun kabisat terhitung; bukan helper selisih Carbon 3 yang mengembalikan float).
 * - Sisa hari = `effective_date` .. akhir siklus (inklusif). Tarif harian = nominal siklus / jumlah hari siklus.
 * - Kredit paket lama dan biaya paket baru dihitung per hari lalu dibulatkan half-away-from-zero ke 2 desimal.
 * - `net_amount` = biaya baru - kredit lama (positif untuk upgrade, negatif/kredit untuk downgrade).
 *   Bila tidak proratable, seluruh nilai prorata `0.00`.
 */
class SubscriptionProrationCalculator
{
    private const MONEY_SCALE = 2;

    private const WORK_SCALE = 10;

    /** Interval penagihan -> [satuan, jumlah satuan per 1 interval]. */
    private const INTERVAL_UNITS = [
        'daily' => ['day', 1],
        'weekly' => ['day', 7],
        'monthly' => ['month', 1],
        'quarterly' => ['month', 3],
        'semi_annual' => ['month', 6],
        'annual' => ['month', 12],
    ];

    /**
     * Siklus berjalan: akhir = sehari sebelum `next_billing_date`, mulai = tanggal tagih berikutnya dikurangi satu
     * interval (tidak pernah sebelum `subscriptionStart`). Bila tanggal tagih berikutnya belum melewati awal langganan
     * (periode pertama belum ditagih), siklus = satu interval penuh sejak `subscriptionStart`.
     *
     * @return array{start: string, end: string}
     */
    public function currentCycle(
        string $nextBillingDate,
        string $billingInterval,
        int $intervalCount,
        string $subscriptionStart,
    ): array {
        if (! isset(self::INTERVAL_UNITS[$billingInterval]) || $intervalCount < 1) {
            throw new InvalidArgumentException('Interval penagihan tidak dikenal.');
        }

        [$unit, $perInterval] = self::INTERVAL_UNITS[$billingInterval];
        $amount = $perInterval * $intervalCount;
        $next = $this->date($nextBillingDate);
        $first = $this->date($subscriptionStart);

        $start = $this->shift($next, $unit, -$amount);
        $end = $next->modify('-1 day');

        if ($start < $first) {
            $start = $first;
        }

        if ($end < $start) {
            $end = $this->shift($start, $unit, $amount)->modify('-1 day');
        }

        return ['start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d')];
    }

    /**
     * Periode penagihan di muka yang dimulai pada `periodStart`: akhir = satu interval kemudian dikurangi sehari,
     * `next` = awal periode berikutnya (= tanggal tagih berikutnya).
     *
     * @return array{start: string, end: string, next: string}
     */
    public function billingPeriod(string $periodStart, string $billingInterval, int $intervalCount): array
    {
        [$unit, $perInterval] = $this->intervalUnit($billingInterval, $intervalCount);
        $start = new DateTimeImmutable($periodStart);
        $next = $this->shift($start, $unit, $perInterval * $intervalCount);

        return [
            'start' => $start->format('Y-m-d'),
            'end' => $next->modify('-1 day')->format('Y-m-d'),
            'next' => $next->format('Y-m-d'),
        ];
    }

    /**
     * Jumlah bulan satu siklus penagihan (0 untuk interval harian/mingguan).
     */
    public function monthsPerCycle(string $billingInterval, int $intervalCount): int
    {
        [$unit, $perInterval] = $this->intervalUnit($billingInterval, $intervalCount);

        return $unit === 'month' ? $perInterval * $intervalCount : 0;
    }

    /**
     * Porsi nominal siklus untuk `days` dari `totalDays` hari (2 desimal, half-away-from-zero).
     */
    public function prorate(string $amount, int $days, int $totalDays): string
    {
        return $this->share($amount, $days, $totalDays);
    }

    /**
     * Jumlah hari inklusif `start` .. `end` (mis. 2028-02-01 .. 2028-02-29 = 29).
     */
    public function daysInPeriod(string $start, string $end): int
    {
        $from = $this->date($start);
        $to = $this->date($end);

        if ($to < $from) {
            throw new InvalidArgumentException('Akhir periode tidak boleh sebelum awal periode.');
        }

        return (int) $from->diff($to)->days + 1;
    }

    /**
     * Sisa hari inklusif dari `effectiveDate` sampai akhir siklus; dijepit ke 0..total hari siklus.
     */
    public function remainingDays(string $periodStart, string $periodEnd, string $effectiveDate): int
    {
        $total = $this->daysInPeriod($periodStart, $periodEnd);
        $effective = $this->date($effectiveDate);
        $start = $this->date($periodStart);
        $end = $this->date($periodEnd);

        if ($effective > $end) {
            return 0;
        }

        if ($effective <= $start) {
            return $total;
        }

        return (int) $effective->diff($end)->days + 1;
    }

    /**
     * @param  numeric-string  $oldRecurringAmount  nominal siklus paket lama (harga satuan x kuantitas)
     * @param  numeric-string  $newRecurringAmount  nominal siklus paket baru
     * @return array{
     *     period_start: string,
     *     period_end: string,
     *     effective_date: string,
     *     total_days: int,
     *     remaining_days: int,
     *     is_proratable: bool,
     *     old_recurring_amount: string,
     *     new_recurring_amount: string,
     *     credit_amount: string,
     *     charge_amount: string,
     *     net_amount: string
     * }
     */
    public function calculate(
        string $periodStart,
        string $periodEnd,
        string $effectiveDate,
        string $oldRecurringAmount,
        string $newRecurringAmount,
        bool $isProratable = true,
    ): array {
        $totalDays = $this->daysInPeriod($periodStart, $periodEnd);
        $remainingDays = $this->remainingDays($periodStart, $periodEnd, $effectiveDate);

        $credit = '0.00';
        $charge = '0.00';

        if ($isProratable) {
            $credit = $this->share($oldRecurringAmount, $remainingDays, $totalDays);
            $charge = $this->share($newRecurringAmount, $remainingDays, $totalDays);
        }

        return [
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'effective_date' => $effectiveDate,
            'total_days' => $totalDays,
            'remaining_days' => $remainingDays,
            'is_proratable' => $isProratable,
            'old_recurring_amount' => bcadd($oldRecurringAmount, '0', self::MONEY_SCALE),
            'new_recurring_amount' => bcadd($newRecurringAmount, '0', self::MONEY_SCALE),
            'credit_amount' => $credit,
            'charge_amount' => $charge,
            'net_amount' => $this->normalize(bcsub($charge, $credit, self::MONEY_SCALE)),
        ];
    }

    /**
     * Hasil tanpa prorata (periode pertama belum ditagih): seluruh nilai prorata `0.00`, tanpa siklus.
     *
     * @return array{
     *     period_start: null,
     *     period_end: null,
     *     effective_date: string,
     *     total_days: int,
     *     remaining_days: int,
     *     is_proratable: bool,
     *     old_recurring_amount: string,
     *     new_recurring_amount: string,
     *     credit_amount: string,
     *     charge_amount: string,
     *     net_amount: string
     * }
     */
    public function withoutCycle(string $effectiveDate, string $oldRecurringAmount, string $newRecurringAmount): array
    {
        return [
            'period_start' => null,
            'period_end' => null,
            'effective_date' => $effectiveDate,
            'total_days' => 0,
            'remaining_days' => 0,
            'is_proratable' => false,
            'old_recurring_amount' => bcadd($oldRecurringAmount, '0', self::MONEY_SCALE),
            'new_recurring_amount' => bcadd($newRecurringAmount, '0', self::MONEY_SCALE),
            'credit_amount' => '0.00',
            'charge_amount' => '0.00',
            'net_amount' => '0.00',
        ];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function intervalUnit(string $billingInterval, int $intervalCount): array
    {
        if (! isset(self::INTERVAL_UNITS[$billingInterval]) || $intervalCount < 1) {
            throw new InvalidArgumentException('Interval penagihan tidak dikenal.');
        }

        return self::INTERVAL_UNITS[$billingInterval];
    }

    /**
     * `amount x remaining / total`, dibulatkan half-away-from-zero ke 2 desimal.
     */
    private function share(string $amount, int $remainingDays, int $totalDays): string
    {
        $scaled = bcdiv(
            bcmul($amount, (string) $remainingDays, self::WORK_SCALE),
            (string) $totalDays,
            self::WORK_SCALE,
        );

        return $this->round($scaled);
    }

    private function round(string $value): string
    {
        $half = bccomp($value, '0', self::WORK_SCALE) >= 0 ? '0.005' : '-0.005';

        return $this->normalize(bcadd($value, $half, self::MONEY_SCALE));
    }

    /**
     * Seluruh tanggal diparse sebagai UTC agar selisih hari tidak bergantung pada zona waktu proses/DST.
     */
    private function date(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    /**
     * Hindari "-0.00".
     */
    private function normalize(string $value): string
    {
        return bccomp($value, '0', self::MONEY_SCALE) === 0 ? '0.00' : $value;
    }

    /**
     * Geser tanggal sebanyak `amount` satuan (bertanda). Bulan tidak melimpah: 31 Mar - 1 bulan = 28/29 Feb.
     */
    private function shift(DateTimeImmutable $date, string $unit, int $amount): DateTimeImmutable
    {
        if ($unit === 'day') {
            return $date->modify(sprintf('%+d days', $amount));
        }

        $day = (int) $date->format('j');
        $firstOfMonth = $date->modify('first day of this month')->modify(sprintf('%+d months', $amount));

        return $firstOfMonth->setDate(
            (int) $firstOfMonth->format('Y'),
            (int) $firstOfMonth->format('n'),
            min($day, (int) $firstOfMonth->format('t')),
        );
    }
}
