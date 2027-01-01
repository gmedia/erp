<?php

namespace App\Http\Resources\SalesPromotions;

use App\Models\SalesPromotionCoupon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property SalesPromotionCoupon $resource
 *
 * @mixin SalesPromotionCoupon
 */
class SalesPromotionCouponResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $coupon = $this->resource;

        return [
            'id' => $coupon->id,
            'ulid' => $coupon->ulid,
            'company_id' => $coupon->company_id,
            'sales_promotion_id' => $coupon->sales_promotion_id,
            'code' => $coupon->code,
            'max_uses' => $coupon->max_uses,
            'used_count' => (int) $coupon->used_count,
            'expires_at' => $coupon->expires_at?->toIso8601String(),
            'is_active' => (bool) $coupon->is_active,
            'created_at' => $coupon->created_at?->toIso8601String(),
            'updated_at' => $coupon->updated_at?->toIso8601String(),
        ];
    }
}
