<?php

namespace App\Models;

use Database\Factories\SalesPromotionRedemptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Riwayat pemakaian promosi/kupon (#2302).
 *
 * @property int $id
 * @property int $company_id
 * @property int $sales_promotion_id
 * @property int|null $sales_promotion_coupon_id
 * @property int|null $customer_id
 * @property string $reference_type
 * @property string|null $reference_code
 * @property int|null $reference_id
 * @property string $discount_amount
 * @property Carbon $redeemed_at
 * @property int|null $redeemed_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read SalesPromotion $salesPromotion
 * @property-read SalesPromotionCoupon|null $coupon
 * @property-read Customer|null $customer
 * @property-read User|null $redeemer
 *
 * @method static \Database\Factories\SalesPromotionRedemptionFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SalesPromotionRedemption newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SalesPromotionRedemption newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SalesPromotionRedemption query()
 *
 * @mixin \Eloquent
 */
class SalesPromotionRedemption extends Model
{
    /** @use HasFactory<SalesPromotionRedemptionFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'sales_promotion_id',
        'sales_promotion_coupon_id',
        'customer_id',
        'reference_type',
        'reference_code',
        'reference_id',
        'discount_amount',
        'redeemed_at',
        'redeemed_by',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'reference_type' => 'manual',
    ];

    /**
     * @return BelongsTo<SalesPromotion, $this>
     */
    public function salesPromotion(): BelongsTo
    {
        return $this->belongsTo(SalesPromotion::class);
    }

    /**
     * @return BelongsTo<SalesPromotionCoupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(SalesPromotionCoupon::class, 'sales_promotion_coupon_id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function redeemer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'redeemed_by');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'sales_promotion_id' => 'integer',
            'sales_promotion_coupon_id' => 'integer',
            'customer_id' => 'integer',
            'reference_id' => 'integer',
            'discount_amount' => 'decimal:4',
            'redeemed_at' => 'datetime',
            'redeemed_by' => 'integer',
        ];
    }
}
