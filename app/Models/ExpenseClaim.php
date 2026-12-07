<?php

namespace App\Models;

use App\Contracts\EnforcesApprovalSoD;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Klaim beban karyawan (T3B-PR2, #1049). Dokumen `EXP`.
 *
 * @property int $id
 * @property string $ulid
 * @property string $claim_number
 * @property int $employee_id
 * @property int|null $cash_advance_id
 * @property int $branch_id
 * @property int|null $company_id
 * @property int|null $department_id
 * @property Carbon $claim_date
 * @property string $currency
 * @property string $exchange_rate
 * @property string $total_amount
 * @property string $base_total_amount
 * @property string $excess_return_amount
 * @property string $excess_reimburse_amount
 * @property string|null $notes
 * @property string $status
 * @property int|null $journal_entry_id
 * @property int|null $payment_journal_entry_id
 * @property int|null $reversal_journal_entry_id
 * @property int|null $created_by
 * @property int|null $approved_by
 * @property Carbon|null $posted_at
 * @property Carbon|null $paid_at
 * @property string|null $rejection_reason
 *
 * @mixin \Eloquent
 */
class ExpenseClaim extends Model implements EnforcesApprovalSoD
{
    use BuildsAttributeCasts, HasFactory, HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_POSTED = 'posted';

    public const STATUS_PAID = 'paid';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    /** @var list<string> */
    public const RESOURCE_RELATIONS = ['employee', 'cashAdvance', 'branch', 'department', 'lines.expenseCategory', 'creator'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'claim_number',
        'employee_id',
        'cash_advance_id',
        'branch_id',
        'company_id',
        'department_id',
        'claim_date',
        'currency',
        'exchange_rate',
        'total_amount',
        'base_total_amount',
        'excess_return_amount',
        'excess_reimburse_amount',
        'notes',
        'status',
        'journal_entry_id',
        'payment_journal_entry_id',
        'reversal_journal_entry_id',
        'created_by',
        'approved_by',
        'posted_at',
        'paid_at',
        'rejection_reason',
    ];

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function cashAdvance(): BelongsTo
    {
        return $this->belongsTo(CashAdvance::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return HasMany<ExpenseClaimLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(ExpenseClaimLine::class)->orderBy('id');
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
     * SoD (#1049): pembuat dan karyawan pemohon tidak boleh menyetujui klaimnya sendiri.
     *
     * @return list<int>
     */
    public function forbidsSelfApprovalUserIds(): array
    {
        $ids = [];

        if ($this->created_by !== null) {
            $ids[] = (int) $this->created_by;
        }

        $employeeUserId = $this->employee?->user_id;

        if ($employeeUserId !== null) {
            $ids[] = (int) $employeeUserId;
        }

        return array_values(array_unique($ids));
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts([
                'employee_id',
                'cash_advance_id',
                'branch_id',
                'company_id',
                'department_id',
                'journal_entry_id',
                'payment_journal_entry_id',
                'reversal_journal_entry_id',
                'created_by',
                'approved_by',
            ]),
            ...$this->dateCasts(['claim_date']),
            ...$this->datetimeCasts(['posted_at', 'paid_at']),
            ...$this->decimalCasts(['total_amount', 'base_total_amount', 'excess_return_amount', 'excess_reimburse_amount']),
            ...$this->decimalCasts(['exchange_rate'], 6),
        ];
    }
}
