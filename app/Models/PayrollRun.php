<?php

namespace App\Models;

use App\Contracts\EnforcesApprovalSoD;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Payroll run per cabang, periode, dan jenis (T3A-PR5a, #1055). Memakai ApprovalFlow
 * (approvable: payroll_run) dengan SoD: pengaju dan penerima gaji tidak boleh menyetujui.
 *
 * @property int $id
 * @property string $ulid
 * @property string $document_number
 * @property int $branch_id
 * @property int|null $company_id
 * @property int $period_year
 * @property int $period_month
 * @property string $run_type
 * @property Carbon|null $holiday_date tanggal hari raya, hanya untuk run THR
 * @property string $status
 * @property string $total_gross
 * @property string $total_tax_pph21
 * @property string $total_bpjs_employer
 * @property string $total_bpjs_employee
 * @property string $total_deductions
 * @property string $total_net_pay
 * @property int $employee_count
 * @property int|null $submitted_by
 * @property int|null $approved_by
 * @property Carbon|null $calculated_at
 * @property Carbon|null $approved_at
 * @property string|null $notes
 * @property int|null $journal_entry_id
 * @property int|null $payment_journal_entry_id
 * @property int|null $reversal_journal_entry_id
 * @property int|null $payment_reversal_journal_entry_id
 * @property int|null $payment_bank_account_id
 * @property Carbon|null $posted_at
 * @property int|null $posted_by
 * @property Carbon|null $paid_at
 * @property int|null $paid_by
 * @property Carbon|null $reversed_at
 * @property int|null $reversed_by
 * @property string|null $reversal_reason
 * @property string|null $active_slot_key
 *
 * @mixin \Eloquent
 */
class PayrollRun extends Model implements EnforcesApprovalSoD
{
    use BuildsAttributeCasts, HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_CALCULATED = 'calculated';

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_POSTED = 'posted';

    public const STATUS_PAID = 'paid';

    public const STATUS_REVERSED = 'reversed';

    public const STATUS_CANCELLED = 'cancelled';

    public const TYPE_REGULAR = 'regular';

    public const TYPE_THR = 'thr';

    public const TYPE_BONUS = 'bonus';

    public const TYPE_OFF_CYCLE = 'off_cycle';

    /** @var list<string> */
    public const RUN_TYPES = [self::TYPE_REGULAR, self::TYPE_THR, self::TYPE_BONUS, self::TYPE_OFF_CYCLE];

    /** Status yang boleh dihitung (ulang). */
    public const CALCULABLE_STATUSES = [self::STATUS_DRAFT, self::STATUS_CALCULATED, self::STATUS_REJECTED];

    /** Status yang boleh dibatalkan (membuka kunci absensi dan lembur). */
    public const CANCELLABLE_STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_CALCULATED,
        self::STATUS_PENDING_APPROVAL,
        self::STATUS_REJECTED,
    ];

    /** Status yang slip gaji dan CSV transfernya boleh dibuka. */
    public const PAYABLE_STATUSES = [self::STATUS_APPROVED, self::STATUS_POSTED, self::STATUS_PAID];

    /** Status run yang dihitung sebagai penghasilan/pajak "sudah berjalan" pada tahun yang sama. */
    public const COUNTED_STATUSES = [
        self::STATUS_CALCULATED,
        self::STATUS_PENDING_APPROVAL,
        self::STATUS_APPROVED,
        self::STATUS_POSTED,
        self::STATUS_PAID,
    ];

    /** Status akhir yang melepas slot cabang+periode+jenis agar run pengganti bisa dibuat. */
    public const SLOT_RELEASING_STATUSES = [self::STATUS_CANCELLED, self::STATUS_REVERSED];

    public const DOCUMENT_TYPE = 'payroll_run';

    public const DOCUMENT_PREFIX = 'PAY';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'document_number',
        'branch_id',
        'company_id',
        'period_year',
        'period_month',
        'run_type',
        'holiday_date',
        'status',
        'total_gross',
        'total_tax_pph21',
        'total_bpjs_employer',
        'total_bpjs_employee',
        'total_deductions',
        'total_net_pay',
        'employee_count',
        'submitted_by',
        'approved_by',
        'calculated_at',
        'approved_at',
        'notes',
        'journal_entry_id',
        'payment_journal_entry_id',
        'reversal_journal_entry_id',
        'payment_reversal_journal_entry_id',
        'payment_bank_account_id',
        'posted_at',
        'posted_by',
        'paid_at',
        'paid_by',
        'reversed_at',
        'reversed_by',
        'reversal_reason',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['active_slot_key'];

    protected static function booted(): void
    {
        static::saving(function (self $run): void {
            $run->active_slot_key = in_array($run->status, self::SLOT_RELEASING_STATUSES, true)
                ? null
                : sprintf('%d:%d:%d:%s', $run->branch_id, $run->period_year, $run->period_month, $run->run_type);
        });
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function paymentJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'payment_journal_entry_id');
    }

    public function reversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id');
    }

    public function paymentReversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'payment_reversal_journal_entry_id');
    }

    public function paymentBankAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'payment_bank_account_id');
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function reverser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }

    /**
     * @return HasMany<PayrollItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PayrollItem::class);
    }

    /**
     * @return MorphMany<ApprovalRequest, $this>
     */
    public function approvalRequests(): MorphMany
    {
        return $this->morphMany(ApprovalRequest::class, 'approvable');
    }

    /**
     * SoD: pengaju run dan seluruh karyawan penerima gaji pada run ini tidak boleh menyetujuinya.
     *
     * @return list<int>
     */
    public function forbidsSelfApprovalUserIds(): array
    {
        $userIds = Employee::query()
            ->whereIn('id', $this->items()->select('employee_id'))
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($this->submitted_by !== null) {
            $userIds[] = (int) $this->submitted_by;
        }

        return array_values(array_unique($userIds));
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts(['branch_id', 'company_id', 'period_year', 'period_month', 'employee_count', 'submitted_by', 'approved_by',
                'journal_entry_id', 'payment_journal_entry_id', 'reversal_journal_entry_id', 'payment_reversal_journal_entry_id',
                'payment_bank_account_id', 'posted_by', 'paid_by', 'reversed_by']),
            'holiday_date' => 'date:Y-m-d',
            ...$this->datetimeCasts(['calculated_at', 'approved_at', 'posted_at', 'paid_at', 'reversed_at']),
            ...$this->decimalCasts([
                'total_gross',
                'total_tax_pph21',
                'total_bpjs_employer',
                'total_bpjs_employee',
                'total_deductions',
                'total_net_pay',
            ]),
        ];
    }
}
