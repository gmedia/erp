<?php

namespace App\Services\Subscriptions;

use App\Exceptions\ApiErrorException;
use App\Models\CustomerSubscription;
use App\Models\SubscriptionPlan;
use App\Models\TaxRule;
use App\Services\Tax\TaxRuleLookupService;
use DateTimeImmutable;

/**
 * Menghitung satu tagihan langganan tanpa efek samping (T4A-PR2b, #1090).
 *
 * Dipakai bersama oleh pembuat faktur (`GenerateSubscriptionInvoiceAction`) dan pratinjau penagihan agar angka
 * pratinjau identik dengan faktur yang diterbitkan. Seluruh aritmetika memakai BCMath; harga satuan memakai
 * `unit_price` langganan (hasil `SubscriptionUnitPriceResolver` PR2a) dan jatuh ke resolver bila kosong.
 *
 * Periode: dimulai pada `next_billing_date`, panjang satu interval paket. Bila `end_date` langganan jatuh sebelum
 * akhir periode dan paket dapat diprorata, periode terakhir dipotong ke `end_date` dengan prorata hari (BCMath).
 */
class SubscriptionBillingCalculator
{
    public const TYPE_RECURRING = 'recurring';

    public const TYPE_PRORATED = 'prorated';

    private const SCALE = 2;

    private const WORK_SCALE = 10;

    public function __construct(
        private readonly SubscriptionProrationCalculator $proration,
        private readonly SubscriptionUnitPriceResolver $prices,
        private readonly TaxRuleLookupService $taxRules,
    ) {}

    /**
     * Periode penagihan tanpa harga/pajak: dimulai pada `$startOverride` (default `next_billing_date`), panjang satu
     * interval paket. Bila `end_date` jatuh sebelum akhir periode dan paket dapat diprorata, periode dipotong ke
     * `end_date` dan jenisnya `prorated`.
     *
     * @return array{period_start: string, period_end: string, next_billing_date: string, billing_type: string, cycle_end: string}|null
     *                                                                                                                                  null bila `end_date` langganan sudah lewat sebelum periode dimulai (tidak ada lagi yang ditagih)
     */
    public function period(CustomerSubscription $subscription, ?string $startOverride = null): ?array
    {
        $plan = $subscription->subscriptionPlan;
        $start = $startOverride ?? $subscription->next_billing_date->toDateString();
        $endDate = $subscription->end_date?->toDateString();

        if ($endDate !== null && $endDate < $start) {
            return null;
        }

        $cycle = $this->proration->billingPeriod($start, $plan->billing_interval, (int) $plan->billing_interval_count);

        if ($endDate !== null && $endDate < $cycle['end'] && $plan->is_proratable) {
            return [
                'period_start' => $start,
                'period_end' => $endDate,
                'next_billing_date' => (new DateTimeImmutable($endDate))->modify('+1 day')->format('Y-m-d'),
                'billing_type' => self::TYPE_PRORATED,
                'cycle_end' => $cycle['end'],
            ];
        }

        return [
            'period_start' => $start,
            'period_end' => $cycle['end'],
            'next_billing_date' => $cycle['next'],
            'billing_type' => self::TYPE_RECURRING,
            'cycle_end' => $cycle['end'],
        ];
    }

    /**
     * @return array{
     *     period_start: string,
     *     period_end: string,
     *     next_billing_date: string,
     *     billing_type: string,
     *     quantity: string,
     *     unit_price: string,
     *     line_unit_price: string,
     *     line_quantity: string,
     *     net_amount: string,
     *     prorated_amount: string|null,
     *     tax_group_id: int|null,
     *     tax_percent: string,
     *     tax_amount: string,
     *     total: string,
     *     months_per_cycle: int
     * }|null null bila langganan sudah melewati `end_date` (tidak ada lagi yang ditagih)
     *
     * @throws ApiErrorException bila aturan PPN paket berupa harga inklusif (tidak didukung langganan)
     */
    public function quote(CustomerSubscription $subscription, ?string $startOverride = null): ?array
    {
        $period = $this->period($subscription, $startOverride);

        if ($period === null) {
            return null;
        }

        $plan = $subscription->subscriptionPlan;
        $start = $period['period_start'];
        $quantity = bcadd((string) $subscription->quantity, '0', self::SCALE);
        $unitPrice = $this->unitPrice($subscription, $plan, $quantity, $start);
        $recurring = $this->prices->recurringAmount($unitPrice, $quantity);

        $prorated = null;
        $net = $recurring;
        $lineUnit = $unitPrice;
        $lineQuantity = $quantity;

        if ($period['billing_type'] === self::TYPE_PRORATED) {
            $net = $this->proration->prorate(
                $recurring,
                $this->proration->daysInPeriod($start, $period['period_end']),
                $this->proration->daysInPeriod($start, $period['cycle_end']),
            );
            $prorated = $net;
            $lineUnit = $net;
            $lineQuantity = '1.00';
        }

        [$taxPercent, $taxFactor] = $this->taxRate($plan, $start);
        $tax = $this->roundHalfUp(bcmul($net, $taxFactor, self::WORK_SCALE));

        return [
            'period_start' => $start,
            'period_end' => $period['period_end'],
            'next_billing_date' => $period['next_billing_date'],
            'billing_type' => $period['billing_type'],
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'line_unit_price' => $lineUnit,
            'line_quantity' => $lineQuantity,
            'net_amount' => $net,
            'prorated_amount' => $prorated,
            'tax_group_id' => $plan->tax_group_id,
            'tax_percent' => $taxPercent,
            'tax_amount' => $tax,
            'total' => bcadd($net, $tax, self::SCALE),
            'months_per_cycle' => $period['billing_type'] === self::TYPE_RECURRING
                ? $this->proration->monthsPerCycle($plan->billing_interval, (int) $plan->billing_interval_count)
                : 0,
        ];
    }

    private function unitPrice(CustomerSubscription $subscription, SubscriptionPlan $plan, string $quantity, string $date): string
    {
        if ($subscription->unit_price !== null) {
            return bcadd((string) $subscription->unit_price, '0', self::SCALE);
        }

        return $this->prices->resolve($plan, $subscription->customer, $subscription->branch_id, $quantity, $date)['unit_price'];
    }

    /**
     * Tarif PPN keluaran aktif (persen nominal aturan, 2 desimal; nilai untuk `tax_percent` baris faktur) dan faktor
     * pengali pajak terhadap DPP komersial (`rate x dpp_multiplier / 100`). Tanpa grup pajak / aturan PPN aktif: 0.
     *
     * @return array{0: string, 1: string}
     */
    private function taxRate(SubscriptionPlan $plan, string $date): array
    {
        if ($plan->tax_group_id === null) {
            return ['0.00', '0'];
        }

        $rule = $this->taxRules->activeRulesFor((int) $plan->tax_group_id, $date)
            ->reject(fn (TaxRule $rule): bool => $rule->is_withholding || $rule->tax_type === 'ppn_input')
            ->sortBy(fn (TaxRule $rule): int => $rule->tax_type === 'ppn_output' ? 0 : 1)
            ->first();

        if ($rule === null) {
            return ['0.00', '0'];
        }

        if ($rule->is_inclusive) {
            throw ApiErrorException::translated(422, 'subscription_billing.tax_inclusive_unsupported', 'subscription_billing.tax_inclusive_unsupported');
        }

        $effective = bcmul((string) $rule->rate_percent, (string) $rule->dpp_multiplier, self::WORK_SCALE);

        return [
            $this->roundHalfUp((string) $rule->rate_percent),
            bcdiv($effective, '100', self::WORK_SCALE),
        ];
    }

    private function roundHalfUp(string $value): string
    {
        return bcadd($value, bccomp($value, '0', self::WORK_SCALE) >= 0 ? '0.005' : '-0.005', self::SCALE);
    }
}
