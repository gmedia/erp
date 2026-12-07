<?php

namespace App\Actions\Subscriptions;

use App\Actions\ProductPrices\ResolveProductPriceAction;
use App\Models\Customer;
use App\Models\SubscriptionPlan;
use Illuminate\Support\Carbon;

/**
 * Pratinjau harga paket langganan (T4A-PR1, #1075).
 *
 * Harga satuan berasal dari `ProductPrice` V2 milik produk paket (tier/kategori/cabang) bila ada yang
 * cocok; bila tidak, memakai `price` paket. Seluruh aritmetika memakai BCMath (string), tanpa cast float.
 */
class PreviewSubscriptionPlanPriceAction
{
    private const SCALE = 2;

    private const WORKING_SCALE = 6;

    private const DEFAULT_CURRENCY = 'IDR';

    public function __construct(private readonly ResolveProductPriceAction $resolvePrice) {}

    /**
     * @return array{
     *     unit_price: string,
     *     quantity: string,
     *     recurring_amount: string,
     *     setup_fee: string,
     *     price_source: string,
     *     product_price_id: int|null,
     *     is_tax_inclusive: bool,
     *     currency: string,
     *     effective_date: string
     * }
     */
    public function execute(
        SubscriptionPlan $plan,
        ?int $customerId,
        string $quantity,
        string $effectiveDate,
        ?int $scopedBranchId = null,
    ): array {
        $customer = $customerId !== null ? Customer::query()->find($customerId) : null;
        $currency = $plan->currency !== null ? $plan->currency->code : self::DEFAULT_CURRENCY;

        // Daftar harga V2 hanya berlaku untuk IDR; paket bermata uang lain memakai harga paket.
        $resolved = $currency === self::DEFAULT_CURRENCY
            ? $this->resolvePrice->execute(
                product: $plan->product,
                customerCategoryId: $customer?->category_id,
                branchId: $customer !== null ? $customer->branch_id : $scopedBranchId,
                transactionDate: Carbon::parse($effectiveDate),
                quantity: $quantity,
            )
            : null;

        $fromPriceList = $resolved !== null && $resolved['price_source'] === 'price_list';

        $unitPrice = $fromPriceList ? $resolved['unit_price'] : (string) $plan->price;

        return [
            'unit_price' => $this->roundHalfUp($unitPrice),
            'quantity' => $this->roundHalfUp($quantity),
            'recurring_amount' => $this->roundHalfUp(bcmul($unitPrice, $quantity, self::WORKING_SCALE)),
            'setup_fee' => $this->roundHalfUp((string) $plan->setup_fee),
            'price_source' => $fromPriceList ? 'price_list' : 'plan_price',
            'product_price_id' => $fromPriceList ? $resolved['product_price_id'] : null,
            'is_tax_inclusive' => $fromPriceList ? $resolved['is_tax_inclusive'] : false,
            'currency' => $fromPriceList ? $resolved['currency'] : $currency,
            'effective_date' => $effectiveDate,
        ];
    }

    /**
     * Pembulatan half-up (nilai tidak negatif) dengan BCMath murni, tanpa cast float.
     */
    private function roundHalfUp(string $value): string
    {
        return bcadd($value, '0.005', self::SCALE);
    }
}
