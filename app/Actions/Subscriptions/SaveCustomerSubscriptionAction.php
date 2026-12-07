<?php

namespace App\Actions\Subscriptions;

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerSubscription;
use App\Models\SubscriptionPlan;
use App\Services\Subscriptions\SubscriptionUnitPriceResolver;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * Buat / ubah langganan pelanggan (T4A-PR2a, #1079).
 *
 * - Nomor `SUB-YYYY-NNNN` diterbitkan di dalam transaksi yang sama dengan penyimpanan.
 * - Harga satuan di-resolve dari `ProductPrice` V2 (kategori pelanggan, cabang, kuantitas, tanggal mulai; hanya paket IDR),
 *   fallback ke `price` paket. Ubah tanpa atribut penentu harga (mis. hanya `notes`) mempertahankan `unit_price` tersimpan.
 * - `next_billing_date`: draft = `start_date`; trial = `start_date` + `trial_days` paket.
 * - Ubah hanya untuk status `draft`; status dibaca ulang dengan kunci baris agar tahan balapan.
 */
class SaveCustomerSubscriptionAction
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_TRIAL = 'trial';

    /** Atribut request yang memengaruhi harga satuan. */
    private const PRICING_FIELDS = ['subscription_plan_id', 'quantity', 'start_date'];

    public function __construct(
        private readonly GenerateSubscriptionNumberAction $numbers,
        private readonly SubscriptionUnitPriceResolver $prices,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function create(array $validated, int $branchId): CustomerSubscription
    {
        return TransactionRetrier::run(function () use ($validated, $branchId): CustomerSubscription {
            $plan = SubscriptionPlan::query()->with('product')->findOrFail((int) $validated['subscription_plan_id']);
            $customer = Customer::query()->findOrFail((int) $validated['customer_id']);
            $branch = Branch::query()->findOrFail($branchId);
            $startDate = Carbon::parse((string) $validated['start_date']);
            $status = (string) ($validated['status'] ?? self::STATUS_DRAFT);
            $quantity = $this->quantity($validated['quantity'] ?? null);

            $subscription = CustomerSubscription::query()->create([
                'subscription_number' => $this->numbers->execute($branchId, $startDate, $branch->company_id),
                'company_id' => $branch->company_id ?? $plan->company_id,
                'branch_id' => $branchId,
                'customer_id' => $customer->id,
                'subscription_plan_id' => $plan->id,
                'currency_id' => $plan->currency_id,
                'quantity' => $quantity,
                'unit_price' => $this->unitPrice($plan, $customer, $branchId, $quantity, $startDate),
                'start_date' => $startDate->toDateString(),
                'next_billing_date' => $this->firstBillingDate($status, $startDate, $plan),
                'status' => $status,
                'auto_post_invoice' => (bool) ($validated['auto_post_invoice'] ?? false),
                'recognize_deferred_revenue' => (bool) ($validated['recognize_deferred_revenue'] ?? false),
                'notes' => $validated['notes'] ?? null,
            ]);

            return $subscription->refresh();
        }, 'concurrency.conflict');
    }

    /**
     * @param  array<string, mixed>  $validated  Parsial: atribut yang tidak dikirim memakai nilai `$current`.
     */
    public function update(CustomerSubscription $subscription, array $validated): CustomerSubscription
    {
        return TransactionRetrier::run(function () use ($subscription, $validated): CustomerSubscription {
            $current = CustomerSubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();

            if ($current->status !== self::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'subscription.not_editable', 'subscription.not_editable');
            }

            $plan = SubscriptionPlan::query()->with('product')->findOrFail(
                (int) ($validated['subscription_plan_id'] ?? $current->subscription_plan_id),
            );
            $customer = Customer::query()->findOrFail($current->customer_id);
            $quantity = $this->quantity($validated['quantity'] ?? $current->quantity);
            $startDate = Carbon::parse((string) ($validated['start_date'] ?? $current->start_date->toDateString()));

            // Harga tersimpan dipertahankan bila tidak ada atribut penentu harga yang diubah (mis. PUT hanya `notes`).
            $pricingChanged = array_intersect_key($validated, array_flip(self::PRICING_FIELDS)) !== [];
            $keepPrice = ! $pricingChanged && $current->unit_price !== null ? (string) $current->unit_price : null;

            $current->fill([
                'subscription_plan_id' => $plan->id,
                'currency_id' => $plan->currency_id,
                'quantity' => $quantity,
                'unit_price' => $this->unitPrice($plan, $customer, (int) $current->branch_id, $quantity, $startDate, $keepPrice),
                'start_date' => $startDate->toDateString(),
                'next_billing_date' => $startDate->toDateString(),
                'auto_post_invoice' => (bool) ($validated['auto_post_invoice'] ?? $current->auto_post_invoice),
                'recognize_deferred_revenue' => (bool) ($validated['recognize_deferred_revenue'] ?? $current->recognize_deferred_revenue),
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $current->notes,
            ])->save();

            return $current->refresh();
        }, 'concurrency.conflict');
    }

    private function quantity(mixed $quantity): string
    {
        return bcadd($quantity === null ? '1' : (string) $quantity, '0', 2);
    }

    private function unitPrice(SubscriptionPlan $plan, Customer $customer, int $branchId, string $quantity, Carbon $date, ?string $override = null): string
    {
        return $this->prices->resolve($plan, $customer, $branchId, $quantity, $date->toDateString(), $override)['unit_price'];
    }

    private function firstBillingDate(string $status, Carbon $startDate, SubscriptionPlan $plan): string
    {
        if ($status === self::STATUS_TRIAL) {
            return $startDate->copy()->addDays((int) $plan->trial_days)->toDateString();
        }

        return $startDate->toDateString();
    }
}
