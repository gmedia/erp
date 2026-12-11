<?php

namespace App\Models;

use App\Support\Accounting\BcMath;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Baris barang yang dikirim ke subkontraktor (T6B-PR5, #1343).
 *
 * Kuantitas disimpan sebagai decimal(18,4) dan seluruh perhitungan memakai BCMath; tidak ada cast float.
 *
 * @property int $id
 * @property int $subcontract_order_id
 * @property int $product_id
 * @property string $quantity_sent
 * @property string $quantity_returned
 * @property string $quantity_scrap
 * @property string $unit_cost
 * @property string|null $notes
 * @property-read SubcontractOrder $order
 * @property-read Product $product
 */
class SubcontractOrderItem extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'subcontract_order_id',
        'product_id',
        'quantity_sent',
        'quantity_returned',
        'quantity_scrap',
        'unit_cost',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'subcontract_order_id' => 'integer',
        'product_id' => 'integer',
        'quantity_sent' => 'decimal:4',
        'quantity_returned' => 'decimal:4',
        'quantity_scrap' => 'decimal:4',
        'unit_cost' => 'decimal:4',
    ];

    private static function decimal(mixed $value): string
    {
        return is_string($value) && $value !== '' ? $value : '0';
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(SubcontractOrder::class, 'subcontract_order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Sisa barang di subkontraktor: `sent - returned - scrap`, dibulatkan 4 desimal (half-up BCMath).
     */
    public function quantityRemaining(): string
    {
        $remaining = bcsub(
            bcsub(self::decimal($this->quantity_sent), self::decimal($this->quantity_returned), 8),
            self::decimal($this->quantity_scrap),
            8,
        );

        return bccomp($remaining, '0', 8) < 0 ? '0.0000' : BcMath::round($remaining, 4);
    }
}
