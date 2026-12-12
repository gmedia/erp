<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pengeluaran komponen ke subkontraktor (T6B-PR5, #1343).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $subcontract_order_id
 * @property int $product_id
 * @property int|null $product_lot_id
 * @property int $warehouse_id
 * @property int|null $warehouse_bin_id
 * @property string $quantity
 * @property string $unit_cost
 * @property Carbon $issued_at
 * @property int|null $stock_movement_id
 * @property string|null $notes
 * @property-read SubcontractOrder $order
 * @property-read Product $product
 * @property-read ProductLot|null $productLot
 * @property-read Warehouse $warehouse
 * @property-read WarehouseBin|null $warehouseBin
 * @property-read StockMovement|null $stockMovement
 */
class SubcontractComponentIssue extends Model
{
    use HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'subcontract_order_id',
        'product_id',
        'product_lot_id',
        'warehouse_id',
        'warehouse_bin_id',
        'quantity',
        'unit_cost',
        'issued_at',
        'stock_movement_id',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'subcontract_order_id' => 'integer',
        'product_id' => 'integer',
        'product_lot_id' => 'integer',
        'warehouse_id' => 'integer',
        'warehouse_bin_id' => 'integer',
        'quantity' => 'decimal:4',
        'unit_cost' => 'decimal:4',
        'issued_at' => 'datetime',
        'stock_movement_id' => 'integer',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(SubcontractOrder::class, 'subcontract_order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productLot(): BelongsTo
    {
        return $this->belongsTo(ProductLot::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function warehouseBin(): BelongsTo
    {
        return $this->belongsTo(WarehouseBin::class);
    }

    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }
}
