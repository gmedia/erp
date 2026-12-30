<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satuan tambahan produk: satu `unit` berisi `factor` satuan stok produk (#2246).
 *
 * @property int $id
 * @property int $product_id
 * @property int $unit_id
 * @property numeric-string $factor
 * @property-read Product $product
 * @property-read Unit $unit
 *
 * @mixin \Eloquent
 */
class ProductUnitConversion extends Model
{
    protected $fillable = ['product_id', 'unit_id', 'factor'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    protected function casts(): array
    {
        return ['factor' => 'decimal:4'];
    }
}
