<?php

namespace App\Models;

use App\Models\Concerns\ConvertsToStockUnit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Baris penawaran penjualan. Item bersarang: tidak punya route publik sendiri (cakupan cabang
 * mengikuti header `sales_quotations`).
 *
 * @property int $id
 * @property int $sales_quotation_id
 * @property int|null $product_id
 * @property string $item_type
 * @property int|null $unit_id
 * @property string $conversion_factor
 * @property int|null $account_id
 * @property string $description
 * @property string $quantity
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
 * @property-read SalesQuotation $salesQuotation
 * @property-read Product|null $product
 * @property-read Unit|null $unit
 * @property-read Account|null $account
 * @property-read TaxGroup|null $taxGroup
 * @property-read TaxRule|null $taxRule
 *
 * @method static Builder<static>|SalesQuotationItem newModelQuery()
 * @method static Builder<static>|SalesQuotationItem newQuery()
 * @method static Builder<static>|SalesQuotationItem query()
 *
 * @mixin \Eloquent
 */
class SalesQuotationItem extends Model
{
    use ConvertsToStockUnit, HasFactory;

    public const TYPE_STOCKABLE = 'stockable';

    public const TYPE_SERVICE = 'service';

    public const TYPE_NON_STOCK = 'non_stock';

    public const PRICE_SOURCE_PRICE_LIST = 'price_list';

    public const PRICE_SOURCE_CATALOG_DEFAULT = 'catalog_default';

    public const PRICE_SOURCE_MANUAL_OVERRIDE = 'manual_override';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'sales_quotation_id',
        'product_id',
        'item_type',
        'unit_id',
        'conversion_factor',
        'account_id',
        'description',
        'quantity',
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
        'sales_quotation_id' => 'integer',
        'product_id' => 'integer',
        'unit_id' => 'integer',
        'account_id' => 'integer',
        'quantity' => 'decimal:2',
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
     * @return BelongsTo<SalesQuotation, $this>
     */
    public function salesQuotation(): BelongsTo
    {
        return $this->belongsTo(SalesQuotation::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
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
}
