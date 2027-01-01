<?php

namespace App\Http\Resources\SalesPromotions;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SalesPromotion;
use App\Models\SalesPromotionTarget;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property SalesPromotion $resource
 *
 * @mixin SalesPromotion
 */
class SalesPromotionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $promotion = $this->resource;
        $targets = $promotion->relationLoaded('targets')
            ? $this->targetsPayload($promotion)
            : null;

        return [
            'id' => $promotion->id,
            'ulid' => $promotion->ulid,
            'company_id' => $promotion->company_id,
            'branch_id' => $promotion->branch_id,
            'branch' => $promotion->relationLoaded('branch') && $promotion->branch !== null
                ? ['id' => $promotion->branch->id, 'name' => $promotion->branch->name]
                : null,
            'code' => $promotion->code,
            'name' => $promotion->name,
            'description' => $promotion->description,
            'discount_type' => $promotion->discount_type,
            'discount_value' => $promotion->discount_value,
            'max_discount_amount' => $promotion->max_discount_amount,
            'min_subtotal' => $promotion->min_subtotal,
            'applies_to' => $promotion->applies_to,
            'starts_at' => $promotion->starts_at?->toIso8601String(),
            'ends_at' => $promotion->ends_at?->toIso8601String(),
            'max_total_uses' => $promotion->max_total_uses,
            'max_uses_per_customer' => $promotion->max_uses_per_customer,
            'used_count' => (int) $promotion->used_count,
            'is_stackable' => (bool) $promotion->is_stackable,
            'priority' => (int) $promotion->priority,
            'is_active' => (bool) $promotion->is_active,
            'requires_coupon' => (bool) $promotion->requires_coupon,
            'targets' => $targets,
            'targets_count' => $promotion->getAttribute('targets_count'),
            'coupons_count' => $promotion->getAttribute('coupons_count'),
            'redemptions_count' => $promotion->getAttribute('redemptions_count'),
            'coupons' => $promotion->relationLoaded('coupons')
                ? SalesPromotionCouponResource::collection($promotion->coupons)->resolve($request)
                : null,
            'creator' => $promotion->relationLoaded('creator') && $promotion->creator !== null
                ? ['id' => $promotion->creator->id, 'name' => $promotion->creator->name]
                : null,
            'updater' => $promotion->relationLoaded('updater') && $promotion->updater !== null
                ? ['id' => $promotion->updater->id, 'name' => $promotion->updater->name]
                : null,
            'created_at' => $promotion->created_at?->toIso8601String(),
            'updated_at' => $promotion->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return list<array{id: int, target_type: string, target_id: int, target_name: string|null}>
     */
    private function targetsPayload(SalesPromotion $promotion): array
    {
        $productIds = $promotion->targets
            ->where('target_type', SalesPromotionTarget::TYPE_PRODUCT)
            ->pluck('target_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $categoryIds = $promotion->targets
            ->where('target_type', SalesPromotionTarget::TYPE_CATEGORY)
            ->pluck('target_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $productNames = $productIds === []
            ? []
            : Product::query()->whereIn('id', $productIds)->pluck('name', 'id')->all();

        $categoryNames = $categoryIds === []
            ? []
            : ProductCategory::query()->whereIn('id', $categoryIds)->pluck('name', 'id')->all();

        return $promotion->targets->map(static function (SalesPromotionTarget $target) use ($productNames, $categoryNames): array {
            $name = $target->target_type === SalesPromotionTarget::TYPE_CATEGORY
                ? ($categoryNames[$target->target_id] ?? null)
                : ($productNames[$target->target_id] ?? null);

            return [
                'id' => $target->id,
                'target_type' => $target->target_type,
                'target_id' => $target->target_id,
                'target_name' => is_string($name) ? $name : null,
            ];
        })->values()->all();
    }
}
