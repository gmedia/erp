<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Baris item kontrak Blanket Purchase Agreement (#2304).
 *
 * @property int $id
 * @property int $blanket_purchase_agreement_id
 * @property int $product_id
 * @property int $unit_id
 * @property string $description
 * @property string $agreed_unit_price
 * @property string $contracted_qty
 * @property string $released_qty
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read BlanketPurchaseAgreement $agreement
 * @property-read Product $product
 * @property-read Unit $unit
 */
class BlanketPurchaseAgreementItem extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'blanket_purchase_agreement_id',
        'product_id',
        'unit_id',
        'description',
        'agreed_unit_price',
        'contracted_qty',
        'released_qty',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'blanket_purchase_agreement_id' => 'integer',
        'product_id' => 'integer',
        'unit_id' => 'integer',
        'agreed_unit_price' => 'decimal:4',
        'contracted_qty' => 'decimal:4',
        'released_qty' => 'decimal:4',
    ];

    /**
     * @return BelongsTo<BlanketPurchaseAgreement, $this>
     */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(BlanketPurchaseAgreement::class, 'blanket_purchase_agreement_id');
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
     * Sisa kuantitas yang masih dapat di-release, skala 4 desimal.
     */
    public function remainingQty(): string
    {
        $remaining = bcsub((string) $this->contracted_qty, (string) $this->released_qty, 4);

        return bccomp($remaining, '0', 4) < 0 ? '0.0000' : $remaining;
    }
}
