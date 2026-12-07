<?php

namespace App\Services\Subscriptions;

use App\Actions\ProductPrices\ResolveProductPriceAction;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\SubscriptionPlan;
use Illuminate\Support\Carbon;

/**
 * Resolver harga satuan berulang langganan (T4A-PR2a, #1079).
 *
 * Urutan prioritas:
 * 1. `unitPriceOverride` bila dikirim eksplisit (mis. mempertahankan harga tersimpan);
 * 2. `ProductPrice` V2 milik produk paket (kategori pelanggan, cabang, kuantitas, tanggal efektif) - HANYA untuk
 *    paket IDR, karena daftar harga V2 berdenominasi IDR;
 * 3. `price` paket dalam mata uang paket itu sendiri.
 *
 * Seluruh aritmetika BCMath; pembulatan uang half-up (away from zero) ke 2 desimal.
 */
class SubscriptionUnitPriceResolver
{
    public const SOURCE_OVERRIDE = 'override';

    public const SOURCE_PRICE_LIST = 'price_list';

    public const SOURCE_PLAN = 'plan_price';

    private const SCALE = 2;

    private const WORK_SCALE = 6;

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
        ?string $unitPriceOverride = null,
    ): array {
        if ($unitPriceOverride !== null) {
            return [
                'unit_price' => $this->roundMoney($unitPriceOverride),
                'price_source' => self::SOURCE_OVERRIDE,
                'product_price_id' => null,
            ];
        }

        if ($this->isBaseCurrency($plan)) {
            $resolved = $this->resolvePrice->execute(
                product: $plan->product,
                customerCategoryId: $customer?->category_id,
                branchId: $branchId,
                transactionDate: Carbon::parse($effectiveDate),
                quantity: $quantity,
            );

            if ($resolved['price_source'] === 'price_list') {
                return [
                    'unit_price' => $this->roundMoney($resolved['unit_price']),
                    'price_source' => self::SOURCE_PRICE_LIST,
                    'product_price_id' => $resolved['product_price_id'],
                ];
            }
        }

        return [
            'unit_price' => $this->roundMoney((string) $plan->price),
            'price_source' => self::SOURCE_PLAN,
            'product_price_id' => null,
        ];
    }

    /**
     * Nominal satu siklus: harga satuan x kuantitas (2 desimal, half-up).
     */
    public function recurringAmount(string $unitPrice, string $quantity): string
    {
        return $this->roundMoney(bcmul($unitPrice, $quantity, self::WORK_SCALE));
    }

    /**
     * Pembulatan half-up (away from zero) ke 2 desimal dengan BCMath murni.
     */
    public function roundMoney(string $value): string
    {
        $half = bccomp($value, '0', self::WORK_SCALE) < 0 ? '-0.005' : '0.005';

        return bcadd($value, $half, self::SCALE);
    }

    /**
     * Paket tanpa mata uang dianggap IDR (mata uang dasar, konsisten dengan pratinjau harga paket).
     */
    private function isBaseCurrency(SubscriptionPlan $plan): bool
    {
        if ($plan->currency_id === null) {
            return true;
        }

        $plan->loadMissing('currency');

        return $plan->currency === null || $plan->currency->code === Currency::BASE_IDR;
    }
}
