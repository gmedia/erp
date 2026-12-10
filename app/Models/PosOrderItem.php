<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Baris pesanan POS native (T6C-POS-PR2, #1246). Nominal uang berupa string desimal (BCMath);
 * `dpp_multiplier_snapshot` menyimpan pengali DPP (mis. 11/12 = 0.91666667) agar pajak historis
 * tidak bergeser saat aturan berubah.
 *
 * @property int $id
 * @property int $pos_order_id
 * @property int $product_id
 * @property int $unit_id
 * @property string $quantity
 * @property string $allocated_quantity
 * @property string $shortage_quantity
 * @property string $unit_price
 * @property string $discount_amount
 * @property int|null $tax_rule_id
 * @property string|null $dpp_multiplier_snapshot
 * @property string $dpp_amount
 * @property string $tax_amount
 * @property string $line_total
 * @property string $unit_cost_snapshot
 * @property list<string>|null $scanned_serial_numbers
 * @property string $lot_reconciliation_status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PosOrder $posOrder
 * @property-read Product $product
 * @property-read Unit $unit
 * @property-read TaxRule|null $taxRule
 * @property-read Collection<int, PosStockVariance> $stockVariances
 *
 * @mixin \Eloquent
 */
/**
 * Baris pesanan POS native (T6C-POS-PR2, #1246). `dpp_multiplier_snapshot` menyimpan pengali DPP
 * (mis. 11/12 = 0.91666667) agar pajak historis tidak bergeser saat aturan berubah.
 *
 * @property int $id
 * @property int $pos_order_id
 * @property int $product_id
 * @property int $unit_id
 * @property string $quantity
 * @property string $allocated_quantity
 * @property string $shortage_quantity
 * @property string $unit_price
 * @property string $discount_amount
 * @property int|null $tax_rule_id
 * @property string|null $dpp_multiplier_snapshot
 * @property string $dpp_amount
 * @property string $tax_amount
 * @property string $line_total
 * @property string $unit_cost_snapshot
 * @property list<string>|null $scanned_serial_numbers
 * @property string $lot_reconciliation_status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PosOrder $posOrder
 * @property-read Product $product
 * @property-read Unit $unit
 * @property-read TaxRule|null $taxRule
 * @property-read Collection<int, PosStockVariance> $stockVariances
 */
class PosOrderItem extends Model
{
    public const LOT_NOT_APPLICABLE = 'not_applicable';

    public const LOT_ALLOCATED = 'allocated';

    public const LOT_PENDING_ASSIGNMENT = 'pending_lot_assignment';

    public const LOT_RESOLVED = 'resolved';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'pos_order_id',
        'product_id',
        'unit_id',
        'quantity',
        'allocated_quantity',
        'shortage_quantity',
        'unit_price',
        'discount_amount',
        'tax_rule_id',
        'dpp_multiplier_snapshot',
        'dpp_amount',
        'tax_amount',
        'line_total',
        'unit_cost_snapshot',
        'scanned_serial_numbers',
        'lot_reconciliation_status',
    ];

    /**
     * @return BelongsTo<PosOrder, $this>
     */
    public function posOrder(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class);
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
     * @return BelongsTo<TaxRule, $this>
     */
    public function taxRule(): BelongsTo
    {
        return $this->belongsTo(TaxRule::class);
    }

    /**
     * @return HasMany<PosStockVariance, $this>
     */
    public function stockVariances(): HasMany
    {
        return $this->hasMany(PosStockVariance::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'allocated_quantity' => 'decimal:2',
            'shortage_quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'dpp_multiplier_snapshot' => 'decimal:8',
            'dpp_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'unit_cost_snapshot' => 'decimal:2',
            'scanned_serial_numbers' => 'array',
        ];
    }
}
