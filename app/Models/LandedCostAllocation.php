<?php

namespace App\Models;

use Database\Factories\LandedCostAllocationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hasil alokasi landed cost ke satu baris penerimaan: porsi persediaan vs HPP beserta delta unit cost.
 *
 * @property int $id
 * @property int $landed_cost_id
 * @property int $goods_receipt_item_id
 * @property int $product_id
 * @property int $warehouse_id
 * @property string $original_qty
 * @property string $remaining_qty_at_post
 * @property string $allocated_amount
 * @property string $inventory_amount
 * @property string $cogs_amount
 * @property string $unit_cost_delta
 *
 * @method static Builder<static>|LandedCostAllocation newModelQuery()
 * @method static Builder<static>|LandedCostAllocation newQuery()
 * @method static Builder<static>|LandedCostAllocation query()
 *
 * @mixin \Eloquent
 */
class LandedCostAllocation extends Model
{
    /** @use HasFactory<LandedCostAllocationFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'landed_cost_id',
        'goods_receipt_item_id',
        'product_id',
        'warehouse_id',
        'original_qty',
        'remaining_qty_at_post',
        'allocated_amount',
        'inventory_amount',
        'cogs_amount',
        'unit_cost_delta',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'landed_cost_id' => 'integer',
        'goods_receipt_item_id' => 'integer',
        'product_id' => 'integer',
        'warehouse_id' => 'integer',
        'original_qty' => 'decimal:2',
        'remaining_qty_at_post' => 'decimal:2',
        'allocated_amount' => 'decimal:2',
        'inventory_amount' => 'decimal:2',
        'cogs_amount' => 'decimal:2',
        'unit_cost_delta' => 'decimal:6',
    ];

    /**
     * @return BelongsTo<LandedCost, $this>
     */
    public function landedCost(): BelongsTo
    {
        return $this->belongsTo(LandedCost::class);
    }

    /**
     * @return BelongsTo<GoodsReceiptItem, $this>
     */
    public function goodsReceiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }
}
