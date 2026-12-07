<?php

namespace App\Services\Subscriptions;

use App\Actions\ProductPrices\ResolveProductPriceAction;
use App\Models\Customer;
use App\Models\SubscriptionPlan;
use Illuminate\Support\Carbon;

/**
 * Resolver harga satuan berulang langganan (T4A-PR2a, #1079).
 *
 * Harga diambil dari `ProductPrice` V2 milik produk paket (kategori pelanggan, cabang, kuantitas, tanggal efektif);
 * bila tidak ada daftar harga yang cocok, jatuh ke `price` paket. Tidak ada aritmetika float.
 */
class SubscriptionUnitPriceResolver
{
    public const SOURCE_PRICE_LIST = 'price_list';

    public const SOURCE_PLAN = 'plan_price';

    private const SCALE = 2;

    public function __construct(private readonly ResolveProductPriceAction $resolvePrice) {}

    /**
     * @return array{unit_price: string, price_source: string, product_price_id: int|null}
     */
    public function resolve(
        SubscriptionPlan $plan,
        ?Customer $customer,
        ?int $branchId,
        string $quantity,
        string $effectiveDate,
    ): array {
        $resolved = $this->resolvePrice->execute(
            product: $plan->product,
            customerCategoryId: $customer?->category_id,
            branchId: $branchId,
            transactionDate: Carbon::parse($effectiveDate),
            quantity: $quantity,
        );

        if ($resolved['price_source'] === 'price_list') {
            return [
                'unit_price' => bcadd($resolved['unit_price'], '0', self::SCALE),
                'price_source' => self::SOURCE_PRICE_LIST,
                'product_price_id' => $resolved['product_price_id'],
            ];
        }

        return [
            'unit_price' => bcadd((string) $plan->price, '0', self::SCALE),
            'price_source' => self::SOURCE_PLAN,
            'product_price_id' => null,
        ];
    }

    /**
     * Nominal satu siklus: harga satuan x kuantitas (2 desimal).
     */
    public function recurringAmount(string $unitPrice, string $quantity): string
    {
        return bcmul($unitPrice, $quantity, self::SCALE);
    }
}
