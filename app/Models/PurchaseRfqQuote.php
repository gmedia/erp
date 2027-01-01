<?php

namespace App\Models;

use Database\Factories\PurchaseRfqQuoteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $purchase_rfq_id
 * @property int $purchase_rfq_supplier_id
 * @property int $purchase_rfq_item_id
 * @property numeric $unit_price
 * @property int|null $lead_time_days
 * @property Carbon|null $validity_date
 * @property string|null $notes
 * @property bool $is_selected
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PurchaseRfq $purchaseRfq
 * @property-read PurchaseRfqSupplier $rfqSupplier
 * @property-read PurchaseRfqItem $item
 *
 * @method static \Database\Factories\PurchaseRfqQuoteFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseRfqQuote newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseRfqQuote newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PurchaseRfqQuote query()
 *
 * @mixin \Eloquent
 */
class PurchaseRfqQuote extends Model
{
    /** @use HasFactory<PurchaseRfqQuoteFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'purchase_rfq_id',
        'purchase_rfq_supplier_id',
        'purchase_rfq_item_id',
        'unit_price',
        'lead_time_days',
        'validity_date',
        'notes',
        'is_selected',
    ];

    public function purchaseRfq(): BelongsTo
    {
        return $this->belongsTo(PurchaseRfq::class);
    }

    public function rfqSupplier(): BelongsTo
    {
        return $this->belongsTo(PurchaseRfqSupplier::class, 'purchase_rfq_supplier_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PurchaseRfqItem::class, 'purchase_rfq_item_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:4',
            'lead_time_days' => 'integer',
            'validity_date' => 'date',
            'is_selected' => 'boolean',
        ];
    }
}
