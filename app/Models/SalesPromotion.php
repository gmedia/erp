<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\SalesPromotionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Promosi penjualan deterministik (#2302). URL publik memakai `ulid`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property string $discount_type
 * @property string $discount_value
 * @property string|null $max_discount_amount
 * @property string $min_subtotal
 * @property string $applies_to
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property int|null $max_total_uses
 * @property int|null $max_uses_per_customer
 * @property int $used_count
 * @property bool $is_stackable
 * @property int $priority
 * @property bool $is_active
 * @property bool $requires_coupon
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Company|null $company
 * @property-read Branch|null $branch
 * @property-read User|null $creator
 * @property-read User|null $updater
 * @property-read Collection<int, SalesPromotionTarget> $targets
 * @property-read Collection<int, SalesPromotionCoupon> $coupons
 * @property-read Collection<int, SalesPromotionRedemption> $redemptions
 *
 * @method static Builder<static>|SalesPromotion newModelQuery()
 * @method static Builder<static>|SalesPromotion newQuery()
 * @method static Builder<static>|SalesPromotion query()
 * @method static SalesPromotionFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class SalesPromotion extends Model
{
    /** @use HasFactory<SalesPromotionFactory> */
    use HasFactory, HasPublicUlid, SoftDeletes;

    public const DISCOUNT_TYPE_PERCENT = 'percent';

    public const DISCOUNT_TYPE_FIXED = 'fixed';

    /**
     * @var list<string>
     */
    public const DISCOUNT_TYPES = [
        self::DISCOUNT_TYPE_PERCENT,
        self::DISCOUNT_TYPE_FIXED,
    ];

    public const APPLIES_TO_ALL = 'all';

    public const APPLIES_TO_CATEGORY = 'category';

    public const APPLIES_TO_PRODUCT = 'product';

    /**
     * @var list<string>
     */
    public const APPLIES_TO = [
        self::APPLIES_TO_ALL,
        self::APPLIES_TO_CATEGORY,
        self::APPLIES_TO_PRODUCT,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'code',
        'name',
        'description',
        'discount_type',
        'discount_value',
        'max_discount_amount',
        'min_subtotal',
        'applies_to',
        'starts_at',
        'ends_at',
        'max_total_uses',
        'max_uses_per_customer',
        'used_count',
        'is_stackable',
        'priority',
        'is_active',
        'requires_coupon',
        'created_by',
        'updated_by',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'min_subtotal' => '0.0000',
        'applies_to' => self::APPLIES_TO_ALL,
        'used_count' => 0,
        'is_stackable' => false,
        'priority' => 0,
        'is_active' => true,
        'requires_coupon' => false,
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * @return HasMany<SalesPromotionTarget, $this>
     */
    public function targets(): HasMany
    {
        return $this->hasMany(SalesPromotionTarget::class)->orderBy('id');
    }

    /**
     * @return HasMany<SalesPromotionCoupon, $this>
     */
    public function coupons(): HasMany
    {
        return $this->hasMany(SalesPromotionCoupon::class)->orderBy('id');
    }

    /**
     * @return HasMany<SalesPromotionRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(SalesPromotionRedemption::class)->orderByDesc('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'branch_id' => 'integer',
            'discount_value' => 'decimal:4',
            'max_discount_amount' => 'decimal:4',
            'min_subtotal' => 'decimal:4',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'max_total_uses' => 'integer',
            'max_uses_per_customer' => 'integer',
            'used_count' => 'integer',
            'is_stackable' => 'boolean',
            'priority' => 'integer',
            'is_active' => 'boolean',
            'requires_coupon' => 'boolean',
            'created_by' => 'integer',
            'updated_by' => 'integer',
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
