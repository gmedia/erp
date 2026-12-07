<?php

namespace App\Models;

use App\Contracts\EnforcesApprovalSoD;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Transaksi kas kecil: opening, disbursement, replenishment, dan return (T3B-PR1, #1036).
 *
 * @property int $id
 * @property string $ulid
 * @property string $transaction_number
 * @property int $petty_cash_fund_id
 * @property int $branch_id
 * @property int|null $company_id
 * @property string $type
 * @property Carbon $transaction_date
 * @property int|null $expense_category_id
 * @property int|null $department_id
 * @property int|null $counterpart_account_id
 * @property string $amount
 * @property string $description
 * @property string|null $receipt_path
 * @property string $status
 * @property int|null $journal_entry_id
 * @property int|null $reversal_journal_entry_id
 * @property int|null $created_by
 * @property int|null $approved_by
 * @property Carbon|null $posted_at
 *
 * @mixin \Eloquent
 */
class PettyCashTransaction extends Model implements EnforcesApprovalSoD
{
    use BuildsAttributeCasts, HasFactory, HasPublicUlid;

    public const TYPE_OPENING = 'opening';

    public const TYPE_DISBURSEMENT = 'disbursement';

    public const TYPE_REPLENISHMENT = 'replenishment';

    public const TYPE_RETURN = 'return';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    public const STATUS_CANCELLED = 'cancelled';

    /** @var list<string> */
    public const RESOURCE_RELATIONS = ['fund', 'branch', 'expenseCategory', 'department', 'counterpartAccount', 'creator'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'transaction_number',
        'petty_cash_fund_id',
        'branch_id',
        'company_id',
        'type',
        'transaction_date',
        'expense_category_id',
        'department_id',
        'counterpart_account_id',
        'amount',
        'description',
        'receipt_path',
        'status',
        'journal_entry_id',
        'reversal_journal_entry_id',
        'created_by',
        'approved_by',
        'posted_at',
    ];

    public function fund(): BelongsTo
    {
        return $this->belongsTo(PettyCashFund::class, 'petty_cash_fund_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function expenseCategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function counterpartAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'counterpart_account_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function reversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * SoD (#1036): pembuat transaksi tidak boleh menyetujui atau memposting transaksinya sendiri.
     *
     * @return list<int>
     */
    public function forbidsSelfApprovalUserIds(): array
    {
        return $this->created_by !== null ? [(int) $this->created_by] : [];
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts([
                'petty_cash_fund_id',
                'branch_id',
                'company_id',
                'expense_category_id',
                'department_id',
                'counterpart_account_id',
                'journal_entry_id',
                'reversal_journal_entry_id',
                'created_by',
                'approved_by',
            ]),
            ...$this->dateCasts(['transaction_date']),
            ...$this->datetimeCasts(['posted_at']),
            ...$this->decimalCasts(['amount']),
        ];
    }
}
