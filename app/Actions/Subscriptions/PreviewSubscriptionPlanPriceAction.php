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
    public function execute(SubscriptionPlan $plan, ?int $customerId, string $quantity, string $effectiveDate): array
    {
        $customer = $customerId !== null ? Customer::query()->find($customerId) : null;
        $resolved = $this->resolvePrice->execute(
            product: $plan->product,
            customerCategoryId: $customer?->category_id,
            branchId: $customer?->branch_id,
            transactionDate: Carbon::parse($effectiveDate),
            quantity: $quantity,
        );

        $fromPriceList = $resolved['price_source'] === 'price_list';

        $unitPrice = $fromPriceList ? $resolved['unit_price'] : (string) $plan->price;

        return [
            'unit_price' => bcadd($unitPrice, '0', self::SCALE),
            'quantity' => bcadd($quantity, '0', self::SCALE),
            'recurring_amount' => bcmul($unitPrice, $quantity, self::SCALE),
            'setup_fee' => bcadd((string) $plan->setup_fee, '0', self::SCALE),
            'price_source' => $fromPriceList ? 'price_list' : 'plan_price',
            'product_price_id' => $fromPriceList ? $resolved['product_price_id'] : null,
            'is_tax_inclusive' => $fromPriceList ? $resolved['is_tax_inclusive'] : false,
            'currency' => $fromPriceList ? $resolved['currency'] : 'IDR',
            'effective_date' => $effectiveDate,
        ];
    }
}
