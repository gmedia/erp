<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Item refund POS (T6C-POS-PR3, #1250). Nominal uang berupa string desimal (BCMath), bukan float.
 *
 * @property int $id
 * @property int $pos_refund_id
 * @property int $pos_order_item_id
 * @property int $product_id
 * @property string $quantity
 * @property string $dpp_amount
 * @property string $tax_amount
 * @property string $line_total
 * @property array<int, mixed>|null $returned_lot_allocations
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class PosRefundItem extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'pos_refund_id',
        'pos_order_item_id',
        'product_id',
        'quantity',
        'dpp_amount',
        'tax_amount',
        'line_total',
        'returned_lot_allocations',
    ];

    public function refund(): BelongsTo
    {
        return $this->belongsTo(PosRefund::class, 'pos_refund_id');
    }

    /**
     * @return BelongsTo<PosOrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(PosOrderItem::class, 'pos_order_item_id');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'dpp_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'returned_lot_allocations' => 'array',
        ];
    }
}
