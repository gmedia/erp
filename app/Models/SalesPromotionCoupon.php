<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\SalesPromotionCouponFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Kupon promosi (#2302). Kode unik per perusahaan; URL publik memakai `ulid`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $sales_promotion_id
 * @property string $code
 * @property int|null $max_uses
 * @property int $used_count
 * @property Carbon|null $expires_at
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read SalesPromotion $salesPromotion
 * @property-read Collection<int, SalesPromotionRedemption> $redemptions
 *
 * @method static \Database\Factories\SalesPromotionCouponFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SalesPromotionCoupon newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SalesPromotionCoupon newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SalesPromotionCoupon query()
 *
 * @mixin \Eloquent
 */
class SalesPromotionCoupon extends Model
{
    /** @use HasFactory<SalesPromotionCouponFactory> */
    use HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'sales_promotion_id',
        'code',
        'max_uses',
        'used_count',
        'expires_at',
        'is_active',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'used_count' => 0,
        'is_active' => true,
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<SalesPromotion, $this>
     */
    public function salesPromotion(): BelongsTo
    {
        return $this->belongsTo(SalesPromotion::class);
    }

    /**
     * @return HasMany<SalesPromotionRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(SalesPromotionRedemption::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'sales_promotion_id' => 'integer',
            'max_uses' => 'integer',
            'used_count' => 'integer',
            'expires_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Entitas baru tidak punya klien id numerik lama: hanya ULID yang diterima.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
