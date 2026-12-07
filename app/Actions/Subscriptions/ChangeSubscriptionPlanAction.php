<?php

namespace App\Actions\Subscriptions;

use App\Exceptions\ApiErrorException;
use App\Models\CustomerSubscription;
use App\Models\SubscriptionPlan;
use App\Services\Subscriptions\SubscriptionProrationCalculator;
use App\Services\Subscriptions\SubscriptionUnitPriceResolver;
use App\Support\Database\TransactionRetrier;

/**
 * Upgrade / downgrade paket langganan dengan prorata harian (T4A-PR2a, #1079).
 *
 * - Hanya langganan `active` yang boleh diganti paketnya (preview & execute, HTTP 422 bila tidak).
 * - Paket lama & baru wajib bermata uang dan interval penagihan sama (422); prorata lintas mata uang/interval tidak bermakna.
 * - Prorata hanya berlaku bila langganan sudah punya `SubscriptionBillingRecord` nyata (bukan sekadar
 *   `next_billing_date` > `start_date`, yang juga terjadi pada langganan baru aktif dari trial) dan KEDUA paket
 *   `is_proratable`. Selain itu seluruh nilai prorata `0.00`.
 * `preview()` tidak menulis DB; `execute()` mengunci baris langganan lalu mengganti paket, harga satuan, dan kuantitas.
 */
class ChangeSubscriptionPlanAction
{
    public const DIRECTION_UPGRADE = 'upgrade';

    public const DIRECTION_DOWNGRADE = 'downgrade';

    public const DIRECTION_LATERAL = 'lateral';

    private const ACTIVE_STATUS = 'active';

    public function __construct(
        private readonly SubscriptionUnitPriceResolver $prices,
        private readonly SubscriptionProrationCalculator $calculator,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function preview(
        CustomerSubscription $subscription,
        SubscriptionPlan $newPlan,
        ?string $quantity,
        string $effectiveDate,
    ): array {
        $oldPlan = $subscription->subscriptionPlan;

        if ($subscription->status !== self::ACTIVE_STATUS) {
            throw ApiErrorException::translated(422, 'subscription.invalid_transition', 'subscription.invalid_transition');
        }

        if ($oldPlan->id === $newPlan->id) {
            throw ApiErrorException::translated(422, 'subscription.same_plan', 'subscription.same_plan');
        }

        $this->guardComparablePlans($oldPlan, $newPlan);

        $oldQuantity = bcadd((string) $subscription->quantity, '0', 2);
        $newQuantity = bcadd($quantity ?? $oldQuantity, '0', 2);
        $oldUnit = $subscription->unit_price !== null
            ? bcadd((string) $subscription->unit_price, '0', 2)
            : $this->resolve($oldPlan, $subscription, $oldQuantity, $effectiveDate)['unit_price'];
        $newPrice = $this->resolve($newPlan, $subscription, $newQuantity, $effectiveDate);

        $oldRecurring = $this->prices->recurringAmount($oldUnit, $oldQuantity);
        $newRecurring = $this->prices->recurringAmount($newPrice['unit_price'], $newQuantity);

        return [
            'direction' => $this->direction($oldRecurring, $newRecurring),
            'old_plan_id' => $oldPlan->id,
            'new_plan_id' => $newPlan->id,
            'old_unit_price' => $oldUnit,
            'new_unit_price' => $newPrice['unit_price'],
            'old_quantity' => $oldQuantity,
            'new_quantity' => $newQuantity,
            'price_source' => $newPrice['price_source'],
            'product_price_id' => $newPrice['product_price_id'],
            'proration' => $this->proration($subscription, $oldPlan, $newPlan, $effectiveDate, $oldRecurring, $newRecurring),
        ];
    }

    /**
     * @return array{subscription: CustomerSubscription, preview: array<string, mixed>}
     */
    public function execute(
        CustomerSubscription $subscription,
        SubscriptionPlan $newPlan,
        ?string $quantity,
        string $effectiveDate,
    ): array {
        return TransactionRetrier::run(function () use ($subscription, $newPlan, $quantity, $effectiveDate): array {
            $current = CustomerSubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();

            if ($current->status !== self::ACTIVE_STATUS) {
                throw ApiErrorException::translated(422, 'subscription.invalid_transition', 'subscription.invalid_transition');
            }

            $current->load(['subscriptionPlan', 'customer']);
            $preview = $this->preview($current, $newPlan, $quantity, $effectiveDate);

            $current->forceFill([
                'subscription_plan_id' => $newPlan->id,
                'currency_id' => $newPlan->currency_id,
                'quantity' => $preview['new_quantity'],
                'unit_price' => $preview['new_unit_price'],
            ])->save();

            return ['subscription' => $current->refresh(), 'preview' => $preview];
        }, 'concurrency.conflict');
    }

    /**
     * @return array<string, mixed>
     */
    private function proration(
        CustomerSubscription $subscription,
        SubscriptionPlan $oldPlan,
        SubscriptionPlan $newPlan,
        string $effectiveDate,
        string $oldRecurring,
        string $newRecurring,
    ): array {
        $billed = $subscription->status === self::ACTIVE_STATUS && $subscription->billingRecords()->exists();

        if (! $billed) {
            return $this->calculator->withoutCycle($effectiveDate, $oldRecurring, $newRecurring);
        }

        $cycle = $this->calculator->currentCycle(
            $subscription->next_billing_date->toDateString(),
            $oldPlan->billing_interval,
            (int) $oldPlan->billing_interval_count,
            $subscription->start_date->toDateString(),
        );

        if ($effectiveDate < $cycle['start'] || $effectiveDate > $cycle['end']) {
            throw ApiErrorException::translated(422, 'subscription.effective_date_out_of_cycle', 'subscription.effective_date_out_of_cycle');
        }

        return $this->calculator->calculate(
            $cycle['start'],
            $cycle['end'],
            $effectiveDate,
            $oldRecurring,
            $newRecurring,
            (bool) $oldPlan->is_proratable && (bool) $newPlan->is_proratable,
        );
    }

    /**
     * Paket lama & baru wajib bermata uang dan interval penagihan sama.
     */
    private function guardComparablePlans(SubscriptionPlan $oldPlan, SubscriptionPlan $newPlan): void
    {
        if ($oldPlan->currency_id !== $newPlan->currency_id) {
            throw ApiErrorException::translated(422, 'subscription.currency_mismatch', 'subscription.currency_mismatch');
        }

        if ($oldPlan->billing_interval !== $newPlan->billing_interval
            || (int) $oldPlan->billing_interval_count !== (int) $newPlan->billing_interval_count) {
            throw ApiErrorException::translated(422, 'subscription.interval_mismatch', 'subscription.interval_mismatch');
        }
    }

    /**
     * @return array{unit_price: string, price_source: string, product_price_id: int|null}
     */
    private function resolve(SubscriptionPlan $plan, CustomerSubscription $subscription, string $quantity, string $date): array
    {
        return $this->prices->resolve($plan, $subscription->customer, $subscription->branch_id, $quantity, $date);
    }

    private function direction(string $oldRecurring, string $newRecurring): string
    {
        return match (bccomp($newRecurring, $oldRecurring, 2)) {
            1 => self::DIRECTION_UPGRADE,
            -1 => self::DIRECTION_DOWNGRADE,
            default => self::DIRECTION_LATERAL,
        };
    }
}
