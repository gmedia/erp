<?php

namespace App\Services\Sales;

use App\Models\Product;
use App\Models\SalesPromotion;
use App\Models\SalesPromotionCoupon;
use App\Models\SalesPromotionRedemption;
use App\Support\Accounting\BcMath;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Mesin evaluasi promosi penjualan deterministik (#2302).
 *
 * Seluruh aritmetika memakai BCMath (string) tanpa cast float. Aturan:
 * - Promosi harus aktif, berada pada jendela waktu, cocok perusahaan/cabang, memenuhi
 *   `min_subtotal`, batas pemakaian total/per pelanggan, dan kupon bila diwajibkan.
 * - Diskon `percent` dibatasi `max_discount_amount` (bila ada) dan tidak melebihi subtotal eligible;
 *   diskon `fixed` tidak melebihi subtotal eligible.
 * - Bila ada kandidat non-stackable, dipilih satu terbaik (`priority DESC`, `discount_amount DESC`,
 *   `id ASC`). Kandidat stackable digabung berurutan (`priority DESC`, `id ASC`) sampai sisa subtotal
 *   habis. Strategi dengan total diskon tertinggi dipilih; bila seri, non-stackable diutamakan
 *   karena lebih sedikit promosi. Seluruh hasil terurut deterministik.
 */
final class SalesPromotionCalculator
{
    private const MONEY_SCALE = 4;

    private const WORK_SCALE = 8;

    private const ZERO = '0.0000';

    /**
     * @param  array<string, mixed>  $context
     * @return array{
     *     subtotal: string,
     *     total_discount: string,
     *     final_total: string,
     *     applied_promotions: list<array<string, mixed>>,
     *     rejected: list<array{promotion_id: int, promotion_code: string, reason: string}>
     * }
     */
    public function evaluate(array $context): array
    {
        $companyId = $this->positiveInt($context['company_id'] ?? null);

        if ($companyId === null) {
            throw new InvalidArgumentException('company_id is required for promotion evaluation.');
        }

        $branchId = $this->nullableInt($context['branch_id'] ?? null);
        $customerId = $this->nullableInt($context['customer_id'] ?? null);
        $evaluatedAt = $this->resolveDate($context['evaluated_at'] ?? null);
        $couponCode = $this->normalizeCouponCode($context['coupon_code'] ?? null);
        [$items, $subtotal] = $this->normalizeItems($context);
        $promotionIds = $this->normalizePromotionIds($context['promotion_ids'] ?? null);

        $coupon = $couponCode === null
            ? null
            : SalesPromotionCoupon::query()
                ->where('company_id', $companyId)
                ->whereRaw('UPPER(code) = ?', [strtoupper($couponCode)])
                ->first();

        $promotions = SalesPromotion::query()
            ->where('company_id', $companyId)
            ->with('targets')
            ->when($promotionIds !== [], fn ($query) => $query->whereIn('id', $promotionIds))
            ->orderByDesc('priority')
            ->orderBy('id')
            ->get();

        $promotionIdsNeedingCustomerCount = [];

        foreach ($promotions as $promotion) {
            if ($promotion->max_uses_per_customer !== null) {
                $promotionIdsNeedingCustomerCount[] = (int) $promotion->id;
            }
        }

        $redemptionCounts = $this->redemptionCountsForCustomer(
            $companyId,
            $customerId,
            $promotionIdsNeedingCustomerCount,
        );

        $rejected = [];
        $eligible = [];

        foreach ($promotions as $promotion) {
            $reason = $this->ineligibilityReason(
                $promotion,
                $companyId,
                $branchId,
                $customerId,
                $evaluatedAt,
                $coupon,
                $couponCode,
                $redemptionCounts,
            );

            if ($reason !== null) {
                $rejected[] = $this->rejectedEntry($promotion, $reason);

                continue;
            }

            $eligibleSubtotal = $this->eligibleSubtotal($promotion, $items, $subtotal);

            if (bccomp($eligibleSubtotal, self::ZERO, self::MONEY_SCALE) <= 0) {
                $rejected[] = $this->rejectedEntry($promotion, 'no_eligible_items');

                continue;
            }

            if (bccomp($eligibleSubtotal, $this->decimal4($promotion->min_subtotal), self::MONEY_SCALE) < 0) {
                $rejected[] = $this->rejectedEntry($promotion, 'min_subtotal_not_met');

                continue;
            }

            $discount = $this->discountFor($promotion, $eligibleSubtotal);

            if (bccomp($discount, self::ZERO, self::MONEY_SCALE) <= 0) {
                $rejected[] = $this->rejectedEntry($promotion, 'no_discount');

                continue;
            }

            $promotionCoupon = $coupon !== null && (int) $coupon->sales_promotion_id === (int) $promotion->id
                ? $coupon
                : null;

            $eligible[] = [
                'promotion' => $promotion,
                'coupon' => $promotionCoupon,
                'eligible_subtotal' => $eligibleSubtotal,
                'discount_amount' => $discount,
            ];
        }

        $nonStackable = array_values(array_filter(
            $eligible,
            static fn (array $candidate): bool => ! (bool) $candidate['promotion']->is_stackable,
        ));
        $stackable = array_values(array_filter(
            $eligible,
            static fn (array $candidate): bool => (bool) $candidate['promotion']->is_stackable,
        ));

        usort($nonStackable, function (array $left, array $right): int {
            return ($right['promotion']->priority <=> $left['promotion']->priority)
                ?: (bccomp($right['discount_amount'], $left['discount_amount'], self::MONEY_SCALE))
                ?: ($left['promotion']->id <=> $right['promotion']->id);
        });

        usort($stackable, static function (array $left, array $right): int {
            return ($right['promotion']->priority <=> $left['promotion']->priority)
                ?: ($left['promotion']->id <=> $right['promotion']->id);
        });

        $bestSingle = $nonStackable[0] ?? null;
        $singleTotal = $bestSingle !== null ? $bestSingle['discount_amount'] : self::ZERO;

        $remaining = $subtotal;
        $comboApplied = [];
        $comboRejected = [];

        foreach ($stackable as $candidate) {
            $discount = $candidate['discount_amount'];

            if (bccomp($remaining, self::ZERO, self::MONEY_SCALE) <= 0) {
                $comboRejected[] = $this->rejectedEntry($candidate['promotion'], 'subtotal_exhausted');

                continue;
            }

            if (bccomp($discount, $remaining, self::MONEY_SCALE) > 0) {
                $discount = $remaining;
            }

            if (bccomp($discount, self::ZERO, self::MONEY_SCALE) <= 0) {
                $comboRejected[] = $this->rejectedEntry($candidate['promotion'], 'subtotal_exhausted');

                continue;
            }

            $candidate['discount_amount'] = $discount;
            $comboApplied[] = $candidate;
            $remaining = bcsub($remaining, $discount, self::MONEY_SCALE);
        }

        $comboTotal = bcsub($subtotal, $remaining, self::MONEY_SCALE);
        $chooseCombo = $comboApplied !== []
            && ($bestSingle === null || bccomp($comboTotal, $singleTotal, self::MONEY_SCALE) > 0);

        $applied = [];
        $totalDiscount = self::ZERO;

        if ($chooseCombo) {
            $applied = $comboApplied;
            $totalDiscount = $comboTotal;
            $rejected = [...$rejected, ...$comboRejected];

            foreach ($nonStackable as $candidate) {
                $rejected[] = $this->rejectedEntry($candidate['promotion'], 'not_selected');
            }
        } elseif ($bestSingle !== null) {
            $applied = [$bestSingle];
            $totalDiscount = $singleTotal;

            foreach ($nonStackable as $index => $candidate) {
                if ($index === 0) {
                    continue;
                }

                $rejected[] = $this->rejectedEntry($candidate['promotion'], 'not_selected');
            }

            foreach ($stackable as $candidate) {
                $rejected[] = $this->rejectedEntry($candidate['promotion'], 'not_selected');
            }
        } else {
            $rejected = [...$rejected, ...$comboRejected];
        }

        $finalTotal = bcsub($subtotal, $totalDiscount, self::MONEY_SCALE);

        if (bccomp($finalTotal, self::ZERO, self::MONEY_SCALE) < 0) {
            $finalTotal = self::ZERO;
        }

        $rejected = $this->sortRejected($rejected);

        return [
            'subtotal' => $subtotal,
            'total_discount' => $totalDiscount,
            'final_total' => $finalTotal,
            'applied_promotions' => array_map($this->appliedEntry(...), $applied),
            'rejected' => $rejected,
        ];
    }

    /**
     * Alias eksplisit untuk pemanggil yang memakai istilah "calculate".
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function calculate(array $context): array
    {
        return $this->evaluate($context);
    }

    /**
     * @param  array<int, int>  $redemptionCounts
     */
    private function ineligibilityReason(
        SalesPromotion $promotion,
        int $companyId,
        ?int $branchId,
        ?int $customerId,
        Carbon $evaluatedAt,
        ?SalesPromotionCoupon $coupon,
        ?string $couponCode,
        array $redemptionCounts,
    ): ?string {
        if ((int) $promotion->company_id !== $companyId) {
            return 'company_mismatch';
        }

        if (! (bool) $promotion->is_active) {
            return 'inactive';
        }

        if ($promotion->branch_id !== null && ($branchId === null || (int) $promotion->branch_id !== $branchId)) {
            return 'branch_mismatch';
        }

        if ($promotion->starts_at !== null && $evaluatedAt->lessThan($promotion->starts_at)) {
            return 'not_started';
        }

        if ($promotion->ends_at !== null && $evaluatedAt->greaterThan($promotion->ends_at)) {
            return 'expired';
        }

        if (
            $promotion->max_total_uses !== null
            && (int) $promotion->used_count >= (int) $promotion->max_total_uses
        ) {
            return 'max_total_uses_reached';
        }

        if ($promotion->max_uses_per_customer !== null) {
            if ($customerId === null) {
                return 'customer_required';
            }

            $redemptions = $redemptionCounts[(int) $promotion->id] ?? 0;

            if ($redemptions >= (int) $promotion->max_uses_per_customer) {
                return 'max_uses_per_customer_reached';
            }
        }

        $promotionCoupon = $coupon !== null && (int) $coupon->sales_promotion_id === (int) $promotion->id
            ? $coupon
            : null;

        if ($promotionCoupon !== null) {
            if (! (bool) $promotionCoupon->is_active) {
                return 'coupon_inactive';
            }

            if ($promotionCoupon->expires_at !== null && $evaluatedAt->greaterThan($promotionCoupon->expires_at)) {
                return 'coupon_expired';
            }

            if (
                $promotionCoupon->max_uses !== null
                && (int) $promotionCoupon->used_count >= (int) $promotionCoupon->max_uses
            ) {
                return 'coupon_usage_limit_reached';
            }
        }

        if ((bool) $promotion->requires_coupon) {
            if ($couponCode === null) {
                return 'coupon_required';
            }

            if ($promotionCoupon === null) {
                return 'coupon_invalid';
            }
        }

        return null;
    }

    /**
     * @param  list<int>  $promotionIds
     * @return array<int, int>
     */
    private function redemptionCountsForCustomer(int $companyId, ?int $customerId, array $promotionIds): array
    {
        if ($customerId === null || $promotionIds === []) {
            return [];
        }

        $rows = SalesPromotionRedemption::query()
            ->where('company_id', $companyId)
            ->where('customer_id', $customerId)
            ->whereIn('sales_promotion_id', $promotionIds)
            ->groupBy('sales_promotion_id')
            ->selectRaw('sales_promotion_id, COUNT(*) as redemption_count')
            ->toBase()
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row->sales_promotion_id] = (int) $row->redemption_count;
        }

        return $counts;
    }

    /**
     * @param  list<array{product_id: int|null, product_category_id: int|null, subtotal: string}>  $items
     */
    private function eligibleSubtotal(SalesPromotion $promotion, array $items, string $subtotal): string
    {
        if ($promotion->applies_to === SalesPromotion::APPLIES_TO_ALL) {
            return $subtotal;
        }

        $targetType = $promotion->applies_to === SalesPromotion::APPLIES_TO_CATEGORY
            ? 'category'
            : 'product';

        $targetIds = $promotion->targets
            ->where('target_type', $targetType)
            ->pluck('target_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if ($targetIds === [] || $items === []) {
            return self::ZERO;
        }

        $eligible = self::ZERO;

        foreach ($items as $item) {
            $matches = $targetType === 'category'
                ? ($item['product_category_id'] !== null && in_array($item['product_category_id'], $targetIds, true))
                : ($item['product_id'] !== null && in_array($item['product_id'], $targetIds, true));

            if ($matches) {
                $eligible = bcadd($eligible, $item['subtotal'], self::MONEY_SCALE);
            }
        }

        return $eligible;
    }

    private function discountFor(SalesPromotion $promotion, string $eligibleSubtotal): string
    {
        $value = $this->decimal4($promotion->discount_value);

        if ($promotion->discount_type === SalesPromotion::DISCOUNT_TYPE_PERCENT) {
            $raw = bcdiv(bcmul($eligibleSubtotal, $value, self::WORK_SCALE), '100', self::WORK_SCALE);
            $discount = BcMath::round($raw, self::MONEY_SCALE);
        } else {
            $discount = BcMath::round($value, self::MONEY_SCALE);
        }

        if ($promotion->max_discount_amount !== null) {
            $max = $this->decimal4($promotion->max_discount_amount);

            if (bccomp($discount, $max, self::MONEY_SCALE) > 0) {
                $discount = $max;
            }
        }

        if (bccomp($discount, $eligibleSubtotal, self::MONEY_SCALE) > 0) {
            $discount = $eligibleSubtotal;
        }

        if (bccomp($discount, self::ZERO, self::MONEY_SCALE) < 0) {
            return self::ZERO;
        }

        return $discount;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{0: list<array{product_id: int|null, product_category_id: int|null, subtotal: string}>, 1: string}
     */
    private function normalizeItems(array $context): array
    {
        $rawItems = is_array($context['items'] ?? null) ? $context['items'] : [];

        $productIds = [];

        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                continue;
            }

            $productId = $this->nullableInt($item['product_id'] ?? null);

            if ($productId !== null) {
                $productIds[$productId] = $productId;
            }
        }

        $categoryByProduct = $productIds === []
            ? []
            : Product::query()
                ->whereIn('id', array_values($productIds))
                ->pluck('product_category_id', 'id')
                ->mapWithKeys(static fn (mixed $categoryId, mixed $id): array => [(int) $id => $categoryId !== null ? (int) $categoryId : null])
                ->all();

        $items = [];
        $subtotal = self::ZERO;

        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                continue;
            }

            $lineTotal = $this->lineTotal($item);
            $productId = $this->nullableInt($item['product_id'] ?? null);
            $categoryId = $this->nullableInt($item['product_category_id'] ?? null);

            if ($categoryId === null && $productId !== null && array_key_exists($productId, $categoryByProduct)) {
                $categoryId = $categoryByProduct[$productId];
            }

            $items[] = [
                'product_id' => $productId,
                'product_category_id' => $categoryId,
                'subtotal' => $lineTotal,
            ];
            $subtotal = bcadd($subtotal, $lineTotal, self::MONEY_SCALE);
        }

        if ($items === []) {
            $provided = $this->normalizeDecimal($context['subtotal'] ?? null);
            $subtotal = $provided === null ? self::ZERO : BcMath::round($provided, self::MONEY_SCALE);

            if (bccomp($subtotal, self::ZERO, self::MONEY_SCALE) < 0) {
                $subtotal = self::ZERO;
            }
        }

        return [$items, $subtotal];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function lineTotal(array $item): string
    {
        $provided = $this->normalizeDecimal($item['subtotal'] ?? null);

        if ($provided !== null) {
            $total = BcMath::round($provided, self::MONEY_SCALE);

            return bccomp($total, self::ZERO, self::MONEY_SCALE) < 0 ? self::ZERO : $total;
        }

        $quantity = $this->normalizeDecimal($item['quantity'] ?? null);
        $unitPrice = $this->normalizeDecimal($item['unit_price'] ?? null);

        if ($quantity === null || $unitPrice === null) {
            return self::ZERO;
        }

        $total = BcMath::round(bcmul($quantity, $unitPrice, self::WORK_SCALE), self::MONEY_SCALE);

        return bccomp($total, self::ZERO, self::MONEY_SCALE) < 0 ? self::ZERO : $total;
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>
     */
    private function appliedEntry(array $candidate): array
    {
        /** @var SalesPromotion $promotion */
        $promotion = $candidate['promotion'];
        /** @var SalesPromotionCoupon|null $coupon */
        $coupon = $candidate['coupon'];

        return [
            'promotion_id' => $promotion->id,
            'promotion_ulid' => $promotion->ulid,
            'promotion_code' => $promotion->code,
            'promotion_name' => $promotion->name,
            'discount_type' => $promotion->discount_type,
            'discount_value' => $this->decimal4($promotion->discount_value),
            'eligible_subtotal' => $candidate['eligible_subtotal'],
            'discount_amount' => $candidate['discount_amount'],
            'is_stackable' => (bool) $promotion->is_stackable,
            'priority' => (int) $promotion->priority,
            'coupon_id' => $coupon?->id,
            'coupon_code' => $coupon?->code,
        ];
    }

    /**
     * @return array{promotion_id: int, promotion_code: string, reason: string}
     */
    private function rejectedEntry(SalesPromotion $promotion, string $reason): array
    {
        return [
            'promotion_id' => $promotion->id,
            'promotion_code' => $promotion->code,
            'reason' => $reason,
        ];
    }

    /**
     * @param  list<array{promotion_id: int, promotion_code: string, reason: string}>  $rejected
     * @return list<array{promotion_id: int, promotion_code: string, reason: string}>
     */
    private function sortRejected(array $rejected): array
    {
        usort($rejected, static function (array $left, array $right): int {
            return ($left['promotion_id'] <=> $right['promotion_id'])
                ?: strcmp($left['reason'], $right['reason']);
        });

        return $rejected;
    }

    private function normalizeCouponCode(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return list<int>
     */
    private function normalizePromotionIds(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $ids = [];

        foreach ($value as $item) {
            $id = $this->positiveInt($item);

            if ($id !== null) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    private function resolveDate(mixed $value): Carbon
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (is_string($value) && trim($value) !== '') {
            return Carbon::parse($value);
        }

        return Carbon::now();
    }

    private function normalizeDecimal(mixed $value): ?string
    {
        return BcMath::normalizeDecimalString($value);
    }

    private function decimal4(mixed $value): string
    {
        $normalized = $this->normalizeDecimal($value);

        if ($normalized === null) {
            return self::ZERO;
        }

        $rounded = BcMath::round($normalized, self::MONEY_SCALE);

        return bccomp($rounded, self::ZERO, self::MONEY_SCALE) < 0 ? self::ZERO : $rounded;
    }

    private function positiveInt(mixed $value): ?int
    {
        $int = $this->nullableInt($value);

        return $int !== null && $int > 0 ? $int : null;
    }

    private function nullableInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/\A-?\d+\z/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }
}
