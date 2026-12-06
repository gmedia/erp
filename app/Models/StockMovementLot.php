<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Rincian lot/serial per baris pergerakan stok (T2B-PR1, #991).
 *
 * @property int $id
 * @property int $stock_movement_id
 * @property int|null $product_lot_id
 * @property int|null $product_serial_id
 * @property numeric $quantity
 * @property numeric $unit_cost
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read StockMovement $stockMovement
 * @property-read ProductLot|null $lot
 * @property-read ProductSerial|null $serial
 *
 * @mixin \Eloquent
 */
class StockMovementLot extends Model
{
    use BuildsAttributeCasts, HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'stock_movement_id',
        'product_lot_id',
        'product_serial_id',
        'quantity',
        'unit_cost',
    ];

    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(ProductLot::class, 'product_lot_id');
    }

    public function serial(): BelongsTo
    {
        return $this->belongsTo(ProductSerial::class, 'product_serial_id');
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts([
                'stock_movement_id',
                'product_lot_id',
                'product_serial_id',
            ]),
            ...$this->decimalCasts([
                'quantity',
                'unit_cost',
            ]),
        ];
    }
}
