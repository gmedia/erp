<?php

namespace App\Models;

use Database\Factories\ProductionOrderItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $production_order_id
 * @property int $product_id
 * @property numeric $quantity_planned
 * @property int $unit_id
 * @property numeric $quantity_used
 * @property numeric $unit_cost Cost per unit at time of production
 * @property numeric $cost quantity_used * unit_cost
 * @property numeric $waste_percentage Snapshot waste BOM saat perintah dibuat
 * @property int|null $warehouse_id
 * @property int|null $product_lot_id
 * @property int|null $stock_movement_id
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Product $product
 * @property-read ProductionOrder $productionOrder
 * @property-read Unit|null $unit
 * @property-read Warehouse|null $warehouse
 * @property-read ProductLot|null $productLot
 *
 * @method static \Database\Factories\ProductionOrderItemFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrderItem newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrderItem newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrderItem query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrderItem whereCost($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrderItem whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrderItem whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrderItem whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrderItem whereProductId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrderItem whereProductionOrderId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrderItem whereQuantityPlanned($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrderItem whereQuantityUsed($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrderItem whereUnitCost($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrderItem whereUnitId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProductionOrderItem whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class ProductionOrderItem extends Model
{
    /** @use HasFactory<ProductionOrderItemFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'production_order_id',
        'product_id',
        'quantity_planned',
        'unit_id',
        'quantity_used',
        'unit_cost',
        'cost',
        'notes',
        'waste_percentage',
        'warehouse_id',
        'product_lot_id',
        'stock_movement_id',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'quantity_planned' => 'decimal:4',
        'waste_percentage' => 'decimal:2',
        'quantity_used' => 'decimal:4',
        'unit_cost' => 'decimal:2',
        'cost' => 'decimal:2',
    ];

    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function productLot(): BelongsTo
    {
        return $this->belongsTo(ProductLot::class);
    }

    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }
}
