<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Snapshot perubahan satu baris anggaran dalam sebuah revisi (#2357).
 *
 * @property int $id
 * @property int $budget_revision_id
 * @property int|null $budget_line_id
 * @property int $account_id
 * @property string $previous_amount
 * @property string $new_amount
 * @property string $delta_amount
 * @property string|null $notes
 * @property-read BudgetRevision $revision
 * @property-read BudgetLine|null $budgetLine
 * @property-read Account|null $account
 */
class BudgetRevisionLine extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'budget_revision_id',
        'budget_line_id',
        'account_id',
        'previous_amount',
        'new_amount',
        'delta_amount',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'previous_amount' => 'decimal:2',
        'new_amount' => 'decimal:2',
        'delta_amount' => 'decimal:2',
    ];

    public function revision(): BelongsTo
    {
        return $this->belongsTo(BudgetRevision::class, 'budget_revision_id');
    }

    public function budgetLine(): BelongsTo
    {
        return $this->belongsTo(BudgetLine::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
