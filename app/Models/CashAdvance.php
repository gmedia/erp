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
 * Uang muka karyawan (T3B-PR2, #1049). Dokumen `CA`.
 *
 * @property int $id
 * @property string $ulid
 * @property string $advance_number
 * @property int $employee_id
 * @property int $branch_id
 * @property int|null $company_id
 * @property int|null $department_id
 * @property Carbon $request_date
 * @property Carbon|null $needed_date
 * @property string $currency
 * @property string $exchange_rate
 * @property string $amount
 * @property string $base_amount
 * @property string $settled_amount
 * @property string $returned_amount
 * @property string $purpose
 * @property int|null $payment_account_id
 * @property string $status
 * @property int|null $disbursement_journal_entry_id
 * @property int|null $settlement_journal_entry_id
 * @property int|null $reversal_journal_entry_id
 * @property int|null $created_by
 * @property int|null $approved_by
 * @property Carbon|null $disbursed_at
 * @property Carbon|null $settled_at
 * @property string|null $rejection_reason
 *
 * @mixin \Eloquent
 */
class CashAdvance extends Model implements EnforcesApprovalSoD
{
    use BuildsAttributeCasts, HasFactory, HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_DISBURSED = 'disbursed';

    public const STATUS_PARTIALLY_SETTLED = 'partially_settled';

    public const STATUS_SETTLED = 'settled';

    public const STATUS_CANCELLED = 'cancelled';

    /** Status yang boleh dijadikan dasar klaim beban (sudah dicairkan, belum lunas). */
    public const SETTLABLE_STATUSES = [self::STATUS_DISBURSED, self::STATUS_PARTIALLY_SETTLED];

    /** @var list<string> */
    public const RESOURCE_RELATIONS = ['employee', 'branch', 'department', 'paymentAccount', 'creator'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'advance_number',
        'employee_id',
        'branch_id',
        'company_id',
        'department_id',
        'request_date',
        'needed_date',
        'currency',
        'exchange_rate',
        'amount',
        'base_amount',
        'settled_amount',
        'returned_amount',
        'purpose',
        'payment_account_id',
        'status',
        'disbursement_journal_entry_id',
        'settlement_journal_entry_id',
        'reversal_journal_entry_id',
        'created_by',
        'approved_by',
        'disbursed_at',
        'settled_at',
        'rejection_reason',
    ];

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'payment_account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function expenseClaims(): HasMany
    {
        return $this->hasMany(ExpenseClaim::class);
    }

    /**
     * SoD (#1049): pembuat dan karyawan pemohon tidak boleh menyetujui uang mukanya sendiri.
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
                'branch_id',
                'company_id',
                'department_id',
                'payment_account_id',
                'disbursement_journal_entry_id',
                'settlement_journal_entry_id',
                'reversal_journal_entry_id',
                'created_by',
                'approved_by',
            ]),
            ...$this->dateCasts(['request_date', 'needed_date']),
            ...$this->datetimeCasts(['disbursed_at', 'settled_at']),
            ...$this->decimalCasts(['amount', 'base_amount', 'settled_amount', 'returned_amount']),
            ...$this->decimalCasts(['exchange_rate'], 6),
        ];
    }
}
