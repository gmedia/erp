<?php

namespace App\Models;

use Database\Factories\SalesPromotionTargetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Target promosi: kategori produk atau produk tertentu (#2302).
 *
 * @property int $id
 * @property int $sales_promotion_id
 * @property string $target_type
 * @property int $target_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read SalesPromotion $salesPromotion
 *
 * @method static \Database\Factories\SalesPromotionTargetFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SalesPromotionTarget newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SalesPromotionTarget newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SalesPromotionTarget query()
 *
 * @mixin \Eloquent
 */
class SalesPromotionTarget extends Model
{
    /** @use HasFactory<SalesPromotionTargetFactory> */
    use HasFactory;

    public const TYPE_CATEGORY = 'category';

    public const TYPE_PRODUCT = 'product';

    /**
     * @var list<string>
     */
    public const TYPES = [
        self::TYPE_CATEGORY,
        self::TYPE_PRODUCT,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'sales_promotion_id',
        'target_type',
        'target_id',
    ];

    /**
     * @return BelongsTo<SalesPromotion, $this>
     */
    public function salesPromotion(): BelongsTo
    {
        return $this->belongsTo(SalesPromotion::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sales_promotion_id' => 'integer',
            'target_id' => 'integer',
        ];
    }
}
