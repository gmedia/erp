<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Satu baris hasil MRP per (produk, gudang) (T4B-PR4, #1096). Kuantitas decimal(15,4), dibaca sebagai string.
 *
 * @property int $id
 * @property int $mrp_run_id
 * @property int $product_id
 * @property int $warehouse_id
 * @property numeric $so_gross_demand_qty
 * @property numeric $mo_gross_demand_qty
 * @property numeric $gross_demand_qty
 * @property numeric $on_hand_qty
 * @property numeric $reserved_qty
 * @property numeric $inbound_po_qty
 * @property numeric $inbound_mo_qty
 * @property numeric $min_qty
 * @property numeric $net_available_qty
 * @property numeric $net_shortage_qty
 * @property string $recommended_action
 * @property int|null $bom_version_id
 * @property int|null $generated_purchase_request_id
 * @property int|null $generated_production_order_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read MrpRun $run
 * @property-read Product $product
 * @property-read Warehouse $warehouse
 * @property-read BomVersion|null $bomVersion
 * @property-read PurchaseRequest|null $generatedPurchaseRequest
 * @property-read ProductionOrder|null $generatedProductionOrder
 *
 * @mixin \Eloquent
 */
class MrpRunLine extends Model
{
    public const ACTION_NONE = 'none';

    public const ACTION_PURCHASE_REQUEST = 'purchase_request';

    public const ACTION_PRODUCTION_ORDER = 'production_order';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'mrp_run_id',
        'product_id',
        'warehouse_id',
        'so_gross_demand_qty',
        'mo_gross_demand_qty',
        'gross_demand_qty',
        'on_hand_qty',
        'reserved_qty',
        'inbound_po_qty',
        'inbound_mo_qty',
        'min_qty',
        'net_available_qty',
        'net_shortage_qty',
        'recommended_action',
        'bom_version_id',
        'generated_purchase_request_id',
        'generated_production_order_id',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'so_gross_demand_qty' => 'decimal:4',
        'mo_gross_demand_qty' => 'decimal:4',
        'gross_demand_qty' => 'decimal:4',
        'on_hand_qty' => 'decimal:4',
        'reserved_qty' => 'decimal:4',
        'inbound_po_qty' => 'decimal:4',
        'inbound_mo_qty' => 'decimal:4',
        'min_qty' => 'decimal:4',
        'net_available_qty' => 'decimal:4',
        'net_shortage_qty' => 'decimal:4',
    ];

    /**
     * @return BelongsTo<MrpRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(MrpRun::class, 'mrp_run_id');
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

    /**
     * @return BelongsTo<BomVersion, $this>
     */
    public function bomVersion(): BelongsTo
    {
        return $this->belongsTo(BomVersion::class);
    }

    /**
     * @return BelongsTo<PurchaseRequest, $this>
     */
    public function generatedPurchaseRequest(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequest::class, 'generated_purchase_request_id');
    }

    /**
     * @return BelongsTo<ProductionOrder, $this>
     */
    public function generatedProductionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'generated_production_order_id');
    }
}
