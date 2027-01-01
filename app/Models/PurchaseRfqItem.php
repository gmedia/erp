<?php

namespace App\Models;

use Database\Factories\PurchaseRfqItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $purchase_rfq_id
 * @property int|null $product_id
 * @property int|null $unit_id
 * @property string $description
 * @property numeric $quantity
 * @property numeric|null $target_unit_price
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PurchaseRfq $purchaseRfq
 * @property-read Product|null $product
 * @property-read Unit|null $unit
 *
 * @method static \Database\Factories\PurchaseRfqItemFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseRfqItem newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseRfqItem newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseRfqItem query()
 *
 * @mixin \Eloquent
 */
class PurchaseRfqItem extends Model
{
    /** @use HasFactory<PurchaseRfqItemFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'purchase_rfq_id',
        'product_id',
        'unit_id',
        'description',
        'quantity',
        'target_unit_price',
        'notes',
    ];

    public function purchaseRfq(): BelongsTo
    {
        return $this->belongsTo(PurchaseRfq::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(PurchaseRfqQuote::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'target_unit_price' => 'decimal:4',
        ];
    }
}
