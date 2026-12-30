<?php

namespace App\Models;

use App\Contracts\HasOwningCompany;
use App\Models\Concerns\ConvertsToStockUnit;
use App\Models\Concerns\DerivesCompanyFromRelation;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Baris surat jalan (T1B-PR7, blueprint §3.2 #5). `unit_cost` & `cogs_amount` diisi saat dispatch.
 * `unit_cost` selalu per satuan stok, sedangkan kuantitas memakai satuan dokumen (#2251).
 *
 * @property int $id
 * @property int $delivery_order_id
 * @property int $sales_order_item_id
 * @property int $product_id
 * @property int|null $unit_id
 * @property string $conversion_factor
 * @property int|null $warehouse_bin_id
 * @property string $quantity_ordered
 * @property string $quantity_delivered
 * @property string $unit_cost
 * @property string $cogs_amount
 * @property string|null $notes
 * @property-read DeliveryOrder $deliveryOrder
 * @property-read SalesOrderItem $salesOrderItem
 * @property-read Product|null $product
 * @property-read Unit|null $unit
 */
class DeliveryOrderItem extends Model implements HasOwningCompany
{
    use ConvertsToStockUnit, DerivesCompanyFromRelation, HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'delivery_order_id',
        'sales_order_item_id',
        'product_id',
        'unit_id',
        'conversion_factor',
        'warehouse_bin_id',
        'quantity_ordered',
        'quantity_delivered',
        'unit_cost',
        'cogs_amount',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'delivery_order_id' => 'integer',
        'sales_order_item_id' => 'integer',
        'product_id' => 'integer',
        'unit_id' => 'integer',
        'warehouse_bin_id' => 'integer',
        'quantity_ordered' => 'decimal:2',
        'quantity_delivered' => 'decimal:2',
        'unit_cost' => 'decimal:2',
        'cogs_amount' => 'decimal:2',
    ];

    public function deliveryOrder(): BelongsTo
    {
        return $this->belongsTo(DeliveryOrder::class);
    }

    /**
     * @return BelongsTo<SalesOrderItem, $this>
     */
    public function salesOrderItem(): BelongsTo
    {
        return $this->belongsTo(SalesOrderItem::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * Bin picking opsional (T5C1-PR3): null = posting level gudang (perilaku lama).
     *
     * @return BelongsTo<WarehouseBin, $this>
     */
    public function warehouseBin(): BelongsTo
    {
        return $this->belongsTo(WarehouseBin::class);
    }

    protected function companyOwnerRelation(): string
    {
        return 'deliveryOrder';
    }
}
