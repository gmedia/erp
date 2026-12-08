<?php

namespace App\Services\Subscriptions;

use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionRevenueSchedule;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Membangun jadwal pengakuan pendapatan ditangguhkan (T4A-PR2b, #1090).
 *
 * Nominal bersih tagihan dibagi rata ke `months` bulan (BCMath, dipotong ke 2 desimal); sisa pembulatan jatuh pada
 * bulan terakhir sehingga `SUM(amount) === net` persis. Bulan pertama = bulan awal periode tagihan.
 */
class SubscriptionRevenueScheduleBuilder
{
    private const SCALE = 2;

    /**
     * @return list<string> nominal per bulan; jumlahnya persis `$net`
     */
    public function split(string $net, int $months): array
    {
        if ($months < 1) {
            throw new InvalidArgumentException('Jumlah bulan jadwal harus minimal 1.');
        }

        $share = bcdiv($net, (string) $months, self::SCALE);
        $amounts = array_fill(0, $months, $share);
        $allocated = bcmul($share, (string) ($months - 1), self::SCALE);
        $amounts[$months - 1] = bcsub($net, $allocated, self::SCALE);

        return $amounts;
    }

    /**
     * @return list<SubscriptionRevenueSchedule>
     */
    public function create(
        SubscriptionBillingRecord $record,
        string $net,
        int $months,
        string $periodStart,
        ?int $currencyId,
        string $exchangeRate,
    ): array {
        $first = (new DateTimeImmutable($periodStart))->modify('first day of this month');
        $rows = [];

        foreach ($this->split($net, $months) as $index => $amount) {
            $rows[] = SubscriptionRevenueSchedule::query()->create([
                'company_id' => $record->company_id,
                'branch_id' => $record->branch_id,
                'subscription_billing_record_id' => $record->id,
                'customer_subscription_id' => $record->customer_subscription_id,
                'recognition_month' => $first->modify(sprintf('+%d months', $index))->format('Y-m-d'),
                'amount' => $amount,
                'currency_id' => $currencyId,
                'exchange_rate' => $exchangeRate,
                'status' => SubscriptionRevenueSchedule::STATUS_PENDING,
            ]);
        }

        return $rows;
    }
}
