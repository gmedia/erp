<?php

namespace App\Models;

use App\Contracts\HasOwningCompany;
use App\Models\Concerns\ConvertsToStockUnit;
use App\Models\Concerns\DerivesCompanyFromRelation;
use Database\Factories\SalesOrderItemFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Baris pesanan penjualan (blueprint §3.2 #3). Item bersarang: tidak punya route publik sendiri
 * (cakupan cabang mengikuti header `sales_orders`).
 *
 * @property int $id
 * @property int $sales_order_id
 * @property int|null $sales_quotation_item_id
 * @property int|null $product_id
 * @property int|null $warehouse_id
 * @property string $item_type
 * @property int|null $unit_id
 * @property string $conversion_factor
 * @property int|null $account_id
 * @property string $description
 * @property string $quantity
 * @property string $delivered_quantity
 * @property string $returned_quantity
 * @property string $billed_quantity
 * @property string $unit_price
 * @property string $price_source
 * @property string $discount_percent
 * @property int|null $tax_group_id
 * @property int|null $tax_rule_id
 * @property string $tax_percent
 * @property bool $is_tax_inclusive
 * @property string $tax_amount
 * @property string $line_total
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read SalesOrder $salesOrder
 * @property-read Product|null $product
 * @property-read Warehouse|null $warehouse
 * @property-read Unit|null $unit
 * @property-read Account|null $account
 * @property-read TaxGroup|null $taxGroup
 * @property-read TaxRule|null $taxRule
 *
 * @method static Builder<static>|SalesOrderItem newModelQuery()
 * @method static Builder<static>|SalesOrderItem newQuery()
 * @method static Builder<static>|SalesOrderItem query()
 *
 * @mixin \Eloquent
 */
class SalesOrderItem extends Model implements HasOwningCompany
{
    /** @use HasFactory<SalesOrderItemFactory> */
    use ConvertsToStockUnit, DerivesCompanyFromRelation, HasFactory;

    public const ITEM_TYPE_STOCKABLE = 'stockable';

    public const ITEM_TYPE_SERVICE = 'service';

    public const ITEM_TYPE_NON_STOCK = 'non_stock';

    public const PRICE_SOURCE_PRICE_LIST = 'price_list';

    public const PRICE_SOURCE_CATALOG_DEFAULT = 'catalog_default';

    public const PRICE_SOURCE_MANUAL_OVERRIDE = 'manual_override';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'sales_order_id',
        'sales_quotation_item_id',
        'product_id',
        'warehouse_id',
        'item_type',
        'unit_id',
        'conversion_factor',
        'account_id',
        'description',
        'quantity',
        'delivered_quantity',
        'returned_quantity',
        'billed_quantity',
        'unit_price',
        'price_source',
        'discount_percent',
        'tax_group_id',
        'tax_rule_id',
        'tax_percent',
        'is_tax_inclusive',
        'tax_amount',
        'line_total',
        'sort_order',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'sales_order_id' => 'integer',
        'sales_quotation_item_id' => 'integer',
        'product_id' => 'integer',
        'warehouse_id' => 'integer',
        'unit_id' => 'integer',
        'account_id' => 'integer',
        'quantity' => 'decimal:2',
        'delivered_quantity' => 'decimal:2',
        'returned_quantity' => 'decimal:2',
        'billed_quantity' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'discount_percent' => 'decimal:2',
        'tax_group_id' => 'integer',
        'tax_rule_id' => 'integer',
        'tax_percent' => 'decimal:4',
        'is_tax_inclusive' => 'boolean',
        'tax_amount' => 'decimal:2',
        'line_total' => 'decimal:2',
        'sort_order' => 'integer',
    ];

    /**
     * Baris stok sungguhan: `item_type = stockable` dan produknya bukan jasa.
     * Baris jasa/non-stok tidak membutuhkan gudang dan tidak membuat reservasi.
     */
    public function isStockable(): bool
    {
        return $this->item_type === self::ITEM_TYPE_STOCKABLE
            && $this->product?->type !== 'service';
    }

    /**
     * @return BelongsTo<SalesOrder, $this>
     */
    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    /**
     * @return BelongsTo<SalesQuotationItem, $this>
     */
    public function salesQuotationItem(): BelongsTo
    {
        return $this->belongsTo(SalesQuotationItem::class);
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
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<TaxGroup, $this>
     */
    public function taxGroup(): BelongsTo
    {
        return $this->belongsTo(TaxGroup::class);
    }

    /**
     * @return BelongsTo<TaxRule, $this>
     */
    public function taxRule(): BelongsTo
    {
        return $this->belongsTo(TaxRule::class);
    }

    /**
     * @return HasMany<StockReservation, $this>
     */
    public function stockReservations(): HasMany
    {
        return $this->hasMany(StockReservation::class);
    }

    /**
     * @return MorphMany<TaxDocumentLine, $this>
     */
    public function taxDocumentLines(): MorphMany
    {
        return $this->morphMany(TaxDocumentLine::class, 'taxable_item');
    }

    protected function companyOwnerRelation(): string
    {
        return 'salesOrder';
    }
}
