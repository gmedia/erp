<?php

namespace App\Http\Requests\SalesPromotions\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SalesPromotion;
use App\Models\SalesPromotionTarget;
use App\Support\Accounting\BcMath;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Aturan validasi bersama modul promosi penjualan (#2302).
 */
trait ValidatesSalesPromotionPayload
{
    protected function activeCompanyId(): int
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($this);

        return $companyId !== null ? (int) $companyId : 0;
    }

    /**
     * @param  list<string>  $presence
     * @return list<mixed>
     */
    protected function decimalRules(array $presence = ['required'], bool $positive = true): array
    {
        $rules = [...$presence, 'numeric', 'regex:/\A\d+(?:\.\d+)?\z/'];

        if ($positive) {
            $rules[] = 'gt:0';
        }

        return $rules;
    }

    protected function validateDiscountAndWindow(Validator $validator, ?SalesPromotion $promotion = null): void
    {
        $validator->after(function (Validator $validator) use ($promotion): void {
            $type = $this->input('discount_type', $promotion?->discount_type);
            $value = $this->input('discount_value', $promotion?->discount_value);

            if ($type === SalesPromotion::DISCOUNT_TYPE_PERCENT && is_scalar($value)) {
                $normalized = BcMath::normalizeDecimalString($value);

                if ($normalized !== null && bccomp($normalized, '100', 4) > 0) {
                    $validator->errors()->add(
                        'discount_value',
                        __('sales_promotions.validation.percent_max'),
                    );
                }
            }

            $startsAt = $this->input('starts_at', $promotion?->starts_at?->toIso8601String());
            $endsAt = $this->input('ends_at', $promotion?->ends_at?->toIso8601String());

            if (! is_string($startsAt) || $startsAt === '' || ! is_string($endsAt) || $endsAt === '') {
                return;
            }

            try {
                $start = Carbon::parse($startsAt);
                $end = Carbon::parse($endsAt);

                if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $startsAt) === 1) {
                    $start = $start->startOfDay();
                }

                if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $endsAt) === 1) {
                    $end = $end->endOfDay();
                }

                if ($end->lessThan($start)) {
                    $validator->errors()->add(
                        'ends_at',
                        __('sales_promotions.validation.window_invalid'),
                    );
                }
            } catch (Throwable) {
                // Format tanggal tidak valid sudah ditolak aturan `date`.
            }
        });
    }

    protected function validateTargets(Validator $validator, int $companyId, ?SalesPromotion $promotion = null): void
    {
        $validator->after(function (Validator $validator) use ($companyId, $promotion): void {
            $hasTargetsInput = $this->exists('targets');
            $rawTargets = $this->input('targets');
            $targets = $hasTargetsInput && is_array($rawTargets) ? $rawTargets : [];

            if ($hasTargetsInput) {
                foreach ($targets as $index => $target) {
                    if (! is_array($target)) {
                        continue;
                    }

                    $type = $target['target_type'] ?? null;
                    $id = StrictPositiveInt::coerce($target['target_id'] ?? null);

                    if ($id === null) {
                        continue;
                    }

                    if ($type === SalesPromotionTarget::TYPE_PRODUCT) {
                        $exists = Product::query()->visibleToCompany($companyId)->whereKey($id)->exists();
                    } elseif ($type === SalesPromotionTarget::TYPE_CATEGORY) {
                        $exists = ProductCategory::query()->whereKey($id)->exists();
                    } else {
                        continue;
                    }

                    if (! $exists) {
                        $validator->errors()->add(
                            "targets.{$index}.target_id",
                            __('sales_promotions.validation.target_invalid'),
                        );
                    }
                }
            }

            $defaultAppliesTo = $promotion instanceof SalesPromotion
                ? $promotion->applies_to
                : SalesPromotion::APPLIES_TO_ALL;
            $appliesTo = $this->input('applies_to', $defaultAppliesTo);

            if (! in_array($appliesTo, [SalesPromotion::APPLIES_TO_CATEGORY, SalesPromotion::APPLIES_TO_PRODUCT], true)) {
                return;
            }

            $expectedType = $appliesTo === SalesPromotion::APPLIES_TO_CATEGORY
                ? SalesPromotionTarget::TYPE_CATEGORY
                : SalesPromotionTarget::TYPE_PRODUCT;

            $matching = $hasTargetsInput
                ? collect($targets)->contains(static fn (mixed $target): bool => is_array($target)
                    && ($target['target_type'] ?? null) === $expectedType
                    && StrictPositiveInt::coerce($target['target_id'] ?? null) !== null)
                : ($promotion !== null && $promotion->targets()->where('target_type', $expectedType)->exists());

            if (! $matching) {
                $validator->errors()->add('targets', __('sales_promotions.validation.target_required'));
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    protected function itemRules(): array
    {
        return [
            'items' => ['nullable', 'array', 'min:1', 'required_without:subtotal'],
            'subtotal' => ['nullable', 'numeric', 'min:0', 'regex:/\A\d+(?:\.\d+)?\z/', 'required_without:items'],
            'items.*.product_id' => ['nullable', StrictPositiveInt::rule(), 'exists:products,id'],
            'items.*.product_category_id' => ['nullable', StrictPositiveInt::rule(), 'exists:product_categories,id'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.subtotal' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    protected function validateItems(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $items = $this->input('items');

            if (! is_array($items)) {
                return;
            }

            foreach ($items as $index => $item) {
                if (! is_array($item)) {
                    $validator->errors()->add("items.{$index}", __('sales_promotions.validation.item_invalid'));

                    continue;
                }

                $hasSubtotal = array_key_exists('subtotal', $item) && is_numeric($item['subtotal']);
                $hasQuantityAndPrice = array_key_exists('quantity', $item)
                    && array_key_exists('unit_price', $item)
                    && is_numeric($item['quantity'])
                    && is_numeric($item['unit_price']);

                if (! $hasSubtotal && ! $hasQuantityAndPrice) {
                    $validator->errors()->add(
                        "items.{$index}.subtotal",
                        __('sales_promotions.validation.item_subtotal_required'),
                    );
                }
            }
        });
    }
}
