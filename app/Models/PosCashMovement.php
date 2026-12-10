<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Mutasi kas laci pada shift POS (T6C-POS-PR1, #1244). Nominal uang berupa string desimal (BCMath).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property int $pos_shift_id
 * @property string $movement_type
 * @property string $amount
 * @property int $counter_account_id
 * @property string|null $reason
 * @property int $created_by
 * @property int|null $approved_by
 * @property int|null $journal_entry_id
 * @property string $client_idempotency_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class PosCashMovement extends Model
{
    use HasPublicUlid;

    public const TYPE_OPENING_FLOAT = 'opening_float';

    public const TYPE_CASH_IN = 'cash_in';

    public const TYPE_CASH_DROP = 'cash_drop';

    public const TYPE_PETTY_EXPENSE = 'petty_expense';

    public const TYPE_CLOSING_TRANSFER = 'closing_transfer';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'pos_shift_id',
        'movement_type',
        'amount',
        'counter_account_id',
        'reason',
        'created_by',
        'approved_by',
        'journal_entry_id',
        'client_idempotency_key',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function posShift(): BelongsTo
    {
        return $this->belongsTo(PosShift::class);
    }

    public function counterAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'counter_account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }
}
