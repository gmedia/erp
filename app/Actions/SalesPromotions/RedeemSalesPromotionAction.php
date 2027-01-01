<?php

namespace App\Actions\SalesPromotions;

use App\Exceptions\ApiErrorException;
use App\Models\SalesPromotion;
use App\Models\SalesPromotionCoupon;
use App\Models\SalesPromotionRedemption;
use App\Services\Sales\SalesPromotionCalculator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Redeem promosi secara atomik (#2302): mengunci baris promosi dan kupon
 * (`lockForUpdate()`), mengevaluasi ulang kelayakan di dalam transaksi, lalu
 * menaikkan `used_count` dan mencatat riwayat redemption.
 */
class RedeemSalesPromotionAction
{
    public function __construct(
        private readonly SalesPromotionCalculator $calculator,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(SalesPromotion $promotion, int $companyId, array $data, ?int $userId): SalesPromotionRedemption
    {
        return DB::transaction(function () use ($promotion, $companyId, $data, $userId): SalesPromotionRedemption {
            /** @var SalesPromotion $locked */
            $locked = SalesPromotion::query()
                ->whereKey($promotion->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $locked->company_id !== $companyId) {
                throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
            }

            $couponCode = $this->couponCode($data);
            $coupon = null;

            if ($couponCode !== null) {
                $coupon = SalesPromotionCoupon::query()
                    ->where('sales_promotion_id', $locked->id)
                    ->where('company_id', $companyId)
                    ->whereRaw('UPPER(code) = ?', [strtoupper($couponCode)])
                    ->lockForUpdate()
                    ->first();

                if ($coupon === null) {
                    throw ApiErrorException::translated(422, 'sales_promotion.coupon_invalid', 'sales_promotion.coupon_invalid');
                }
            } elseif ((bool) $locked->requires_coupon) {
                throw ApiErrorException::translated(422, 'sales_promotion.coupon_required', 'sales_promotion.coupon_required');
            }

            $evaluatedAt = $this->resolveDate($data['redeemed_at'] ?? null);

            $result = $this->calculator->evaluate([
                'company_id' => $companyId,
                'branch_id' => $locked->branch_id !== null ? (int) $locked->branch_id : null,
                'customer_id' => $this->nullableInt($data['customer_id'] ?? null),
                'coupon_code' => $couponCode,
                'items' => is_array($data['items'] ?? null) ? $data['items'] : [],
                'subtotal' => $data['subtotal'] ?? null,
                'evaluated_at' => $evaluatedAt,
                'promotion_ids' => [$locked->id],
            ]);

            $applied = null;

            foreach ($result['applied_promotions'] as $entry) {
                if ((int) $entry['promotion_id'] === (int) $locked->id) {
                    $applied = $entry;

                    break;
                }
            }

            if ($applied === null) {
                $reason = 'not_applicable';

                foreach ($result['rejected'] as $rejection) {
                    if ((int) $rejection['promotion_id'] === (int) $locked->id) {
                        $reason = (string) $rejection['reason'];

                        break;
                    }
                }

                throw $this->exceptionForReason($reason);
            }

            $locked->used_count = (int) $locked->used_count + 1;
            $locked->save();

            if ($coupon !== null) {
                $coupon->used_count = (int) $coupon->used_count + 1;
                $coupon->save();
            }

            $referenceType = is_string($data['reference_type'] ?? null) && trim($data['reference_type']) !== ''
                ? trim($data['reference_type'])
                : 'manual';

            return SalesPromotionRedemption::query()->create([
                'company_id' => $companyId,
                'sales_promotion_id' => $locked->id,
                'sales_promotion_coupon_id' => $coupon?->id,
                'customer_id' => $this->nullableInt($data['customer_id'] ?? null),
                'reference_type' => $referenceType,
                'reference_code' => is_string($data['reference_code'] ?? null) && $data['reference_code'] !== ''
                    ? $data['reference_code']
                    : null,
                'reference_id' => $this->nullableInt($data['reference_id'] ?? null),
                'discount_amount' => (string) $applied['discount_amount'],
                'redeemed_at' => $evaluatedAt,
                'redeemed_by' => $userId,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function couponCode(array $data): ?string
    {
        if (! is_string($data['coupon_code'] ?? null)) {
            return null;
        }

        $trimmed = trim($data['coupon_code']);

        return $trimmed === '' ? null : $trimmed;
    }

    private function resolveDate(mixed $value): Carbon
    {
        if (is_string($value) && trim($value) !== '') {
            return Carbon::parse($value);
        }

        return Carbon::now();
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

    private function exceptionForReason(string $reason): ApiErrorException
    {
        $code = match ($reason) {
            'inactive' => 'sales_promotion.inactive',
            'not_started' => 'sales_promotion.not_started',
            'expired' => 'sales_promotion.expired',
            'branch_mismatch' => 'sales_promotion.branch_mismatch',
            'max_total_uses_reached' => 'sales_promotion.usage_limit_reached',
            'customer_required' => 'sales_promotion.customer_required',
            'max_uses_per_customer_reached' => 'sales_promotion.customer_limit_reached',
            'coupon_required' => 'sales_promotion.coupon_required',
            'coupon_invalid' => 'sales_promotion.coupon_invalid',
            'coupon_inactive' => 'sales_promotion.coupon_inactive',
            'coupon_expired' => 'sales_promotion.coupon_expired',
            'coupon_usage_limit_reached' => 'sales_promotion.coupon_usage_limit_reached',
            'min_subtotal_not_met' => 'sales_promotion.min_subtotal_not_met',
            default => 'sales_promotion.not_applicable',
        };

        return ApiErrorException::translated(422, $code, $code);
    }
}
