<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use Database\Factories\RecurringDocumentLineFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Baris template dokumen berulang (#2353).
 *
 * @property int $id
 * @property int $recurring_document_id
 * @property int $line_order
 * @property int|null $product_id
 * @property int|null $account_id
 * @property int|null $unit_id
 * @property string $description
 * @property numeric $quantity
 * @property numeric $unit_price
 * @property numeric $discount_percent
 * @property int|null $tax_rule_id
 * @property numeric $tax_percent
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read RecurringDocument $recurringDocument
 * @property-read Product|null $product
 * @property-read Account|null $account
 * @property-read Unit|null $unit
 * @property-read TaxRule|null $taxRule
 *
 * @method static \Database\Factories\RecurringDocumentLineFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringDocumentLine newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringDocumentLine newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringDocumentLine query()
 */
class RecurringDocumentLine extends Model
{
    /** @use HasFactory<RecurringDocumentLineFactory> */
    use BuildsAttributeCasts, HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'recurring_document_id',
        'line_order',
        'product_id',
        'account_id',
        'unit_id',
        'description',
        'quantity',
        'unit_price',
        'discount_percent',
        'tax_rule_id',
        'tax_percent',
        'notes',
    ];

    /**
     * @return BelongsTo<RecurringDocument, $this>
     */
    public function recurringDocument(): BelongsTo
    {
        return $this->belongsTo(RecurringDocument::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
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
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            ...$this->integerCasts([
                'recurring_document_id',
                'line_order',
                'product_id',
                'account_id',
                'unit_id',
                'tax_rule_id',
            ]),
            ...$this->decimalCasts([
                'quantity',
                'unit_price',
                'discount_percent',
                'tax_percent',
            ]),
        ];
    }
}
