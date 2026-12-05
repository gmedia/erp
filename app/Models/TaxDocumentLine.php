<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Rincian pajak per dokumen/baris (blueprint T1A §3.2-C). Snapshot kalkulasi, bukan master.
 *
 * @property int $id
 * @property int $branch_id
 * @property int|null $company_id
 * @property string $taxable_type
 * @property int $taxable_id
 * @property string|null $taxable_item_type
 * @property int|null $taxable_item_id
 * @property int $tax_rule_id
 * @property int $account_id
 * @property string $tax_type
 * @property bool $is_withholding
 * @property bool $is_creditable
 * @property string $base_amount
 * @property string $dpp_multiplier_snapshot
 * @property string $dpp_amount
 * @property string $rate_percent_snapshot
 * @property string $tax_amount
 * @property string $transaction_currency
 * @property string $tax_exchange_rate
 * @property string $dpp_idr
 * @property string $tax_amount_idr
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|Eloquent $taxable
 * @property-read Model|Eloquent|null $taxableItem
 * @property-read TaxRule $taxRule
 * @property-read Account $account
 * @property-read Branch $branch
 * @property-read Company|null $company
 *
 * @mixin \Eloquent
 */
class TaxDocumentLine extends Model
{
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'branch_id',
        'company_id',
        'taxable_type',
        'taxable_id',
        'taxable_item_type',
        'taxable_item_id',
        'tax_rule_id',
        'account_id',
        'tax_type',
        'is_withholding',
        'is_creditable',
        'base_amount',
        'dpp_multiplier_snapshot',
        'dpp_amount',
        'rate_percent_snapshot',
        'tax_amount',
        'transaction_currency',
        'tax_exchange_rate',
        'dpp_idr',
        'tax_amount_idr',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'branch_id' => 'integer',
        'company_id' => 'integer',
        'taxable_id' => 'integer',
        'taxable_item_id' => 'integer',
        'tax_rule_id' => 'integer',
        'account_id' => 'integer',
        'is_withholding' => 'boolean',
        'is_creditable' => 'boolean',
        'base_amount' => 'decimal:2',
        'dpp_multiplier_snapshot' => 'decimal:8',
        'dpp_amount' => 'decimal:2',
        'rate_percent_snapshot' => 'decimal:4',
        'tax_amount' => 'decimal:2',
        'tax_exchange_rate' => 'decimal:6',
        'dpp_idr' => 'decimal:2',
        'tax_amount_idr' => 'decimal:2',
    ];

    public function taxable(): MorphTo
    {
        return $this->morphTo('taxable');
    }

    public function taxableItem(): MorphTo
    {
        return $this->morphTo('taxable_item');
    }

    public function taxRule(): BelongsTo
    {
        return $this->belongsTo(TaxRule::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
