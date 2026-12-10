<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Shift kasir POS native (T6C-POS-PR1, #1244): kas awal, kas diharapkan, dan selisih kas Z-Report.
 * Nominal uang berupa string desimal (BCMath), bukan float.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property int $warehouse_id
 * @property int $pos_terminal_id
 * @property string $shift_number
 * @property int $cashier_user_id
 * @property int|null $closed_by_user_id
 * @property int|null $approved_variance_by_user_id
 * @property Carbon $opened_at
 * @property Carbon|null $closed_at
 * @property string $opening_cash_amount
 * @property string $expected_cash_amount
 * @property string|null $counted_cash_amount
 * @property string $cash_variance_amount
 * @property string $status
 * @property int|null $closing_journal_entry_id
 * @property string $client_idempotency_key
 * @property string|null $closing_client_idempotency_key
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch $branch
 * @property-read Warehouse $warehouse
 * @property-read PosTerminal $posTerminal
 * @property-read User $cashier
 * @property-read User|null $closedBy
 * @property-read User|null $approvedVarianceBy
 * @property-read JournalEntry|null $closingJournalEntry
 * @property-read Collection<int, PosCashMovement> $cashMovements
 *
 * @mixin \Eloquent
 */
/**
 * Shift kasir POS native (T6C-POS-PR1, #1244): kas awal, kas diharapkan, dan selisih kas Z-Report.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property int $warehouse_id
 * @property int $pos_terminal_id
 * @property string $shift_number
 * @property int $cashier_user_id
 * @property int|null $closed_by_user_id
 * @property int|null $approved_variance_by_user_id
 * @property Carbon $opened_at
 * @property Carbon|null $closed_at
 * @property string $opening_cash_amount
 * @property string $expected_cash_amount
 * @property string|null $counted_cash_amount
 * @property string $cash_variance_amount
 * @property string $status
 * @property int|null $closing_journal_entry_id
 * @property string $client_idempotency_key
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch $branch
 * @property-read Warehouse $warehouse
 * @property-read PosTerminal $posTerminal
 * @property-read User $cashier
 * @property-read User|null $closedBy
 * @property-read User|null $approvedVarianceBy
 * @property-read JournalEntry|null $closingJournalEntry
 * @property-read Collection<int, PosCashMovement> $cashMovements
 */
class PosShift extends Model
{
    use HasPublicUlid;

    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSING_REVIEW = 'closing_review';

    public const STATUS_CLOSED = 'closed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'warehouse_id',
        'pos_terminal_id',
        'shift_number',
        'cashier_user_id',
        'closed_by_user_id',
        'approved_variance_by_user_id',
        'opened_at',
        'closed_at',
        'opening_cash_amount',
        'expected_cash_amount',
        'counted_cash_amount',
        'cash_variance_amount',
        'status',
        'closing_journal_entry_id',
        'client_idempotency_key',
        'closing_client_idempotency_key',
        'notes',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<PosTerminal, $this>
     */
    public function posTerminal(): BelongsTo
    {
        return $this->belongsTo(PosTerminal::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedVarianceBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_variance_by_user_id');
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function closingJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'closing_journal_entry_id');
    }

    /**
     * @return HasMany<PosCashMovement, $this>
     */
    public function cashMovements(): HasMany
    {
        return $this->hasMany(PosCashMovement::class);
    }

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'opening_cash_amount' => 'decimal:2',
            'expected_cash_amount' => 'decimal:2',
            'counted_cash_amount' => 'decimal:2',
            'cash_variance_amount' => 'decimal:2',
        ];
    }
}
