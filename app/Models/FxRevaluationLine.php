<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Snapshot satu item moneter valas terbuka dalam revaluasi (T2A-PR5, #1031).
 *
 * @property int $id
 * @property int $fx_revaluation_id
 * @property int|null $branch_id
 * @property string $source_type
 * @property int $source_id
 * @property string $document_number
 * @property string|null $partner_name
 * @property string $currency
 * @property string $open_foreign_amount
 * @property string $historical_rate
 * @property string $closing_rate
 * @property string $historical_base_amount
 * @property string $revalued_base_amount
 * @property string $unrealized_fx_gain_loss
 */
class FxRevaluationLine extends Model
{
    public const SOURCE_AR_INVOICE = 'ar_invoice';

    public const SOURCE_AP_BILL = 'ap_bill';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'fx_revaluation_id',
        'branch_id',
        'source_type',
        'source_id',
        'document_number',
        'partner_name',
        'currency',
        'open_foreign_amount',
        'historical_rate',
        'closing_rate',
        'historical_base_amount',
        'revalued_base_amount',
        'unrealized_fx_gain_loss',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'fx_revaluation_id' => 'integer',
        'branch_id' => 'integer',
        'source_id' => 'integer',
        'open_foreign_amount' => 'decimal:2',
        'historical_rate' => 'decimal:6',
        'closing_rate' => 'decimal:6',
        'historical_base_amount' => 'decimal:2',
        'revalued_base_amount' => 'decimal:2',
        'unrealized_fx_gain_loss' => 'decimal:2',
    ];

    public function revaluation(): BelongsTo
    {
        return $this->belongsTo(FxRevaluation::class, 'fx_revaluation_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
