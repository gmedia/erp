<?php

namespace App\Http\Resources\SalesPromotions;

use App\Models\SalesPromotionRedemption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property SalesPromotionRedemption $resource
 *
 * @mixin SalesPromotionRedemption
 */
class SalesPromotionRedemptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $redemption = $this->resource;

        return [
            'id' => $redemption->id,
            'company_id' => $redemption->company_id,
            'sales_promotion_id' => $redemption->sales_promotion_id,
            'sales_promotion_coupon_id' => $redemption->sales_promotion_coupon_id,
            'customer_id' => $redemption->customer_id,
            'reference_type' => $redemption->reference_type,
            'reference_code' => $redemption->reference_code,
            'reference_id' => $redemption->reference_id,
            'discount_amount' => $redemption->discount_amount,
            'redeemed_at' => $redemption->redeemed_at->toIso8601String(),
            'redeemed_by' => $redemption->redeemed_by,
            'promotion' => $redemption->relationLoaded('salesPromotion')
                ? [
                    'id' => $redemption->salesPromotion->id,
                    'ulid' => $redemption->salesPromotion->ulid,
                    'code' => $redemption->salesPromotion->code,
                    'name' => $redemption->salesPromotion->name,
                ]
                : null,
            'coupon' => $redemption->relationLoaded('coupon') && $redemption->coupon !== null
                ? [
                    'id' => $redemption->coupon->id,
                    'ulid' => $redemption->coupon->ulid,
                    'code' => $redemption->coupon->code,
                ]
                : null,
            'customer' => $redemption->relationLoaded('customer') && $redemption->customer !== null
                ? ['id' => $redemption->customer->id, 'name' => $redemption->customer->name]
                : null,
            'redeemer' => $redemption->relationLoaded('redeemer') && $redemption->redeemer !== null
                ? ['id' => $redemption->redeemer->id, 'name' => $redemption->redeemer->name]
                : null,
            'created_at' => $redemption->created_at?->toIso8601String(),
        ];
    }
}
