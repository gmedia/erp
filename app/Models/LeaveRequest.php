<?php

namespace App\Models;

use App\Contracts\EnforcesApprovalSoD;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Pengajuan cuti (T3A-PR3a, #1046). Memakai ApprovalFlow (approvable: leave_request).
 *
 * @property int $id
 * @property string $ulid
 * @property string $request_number
 * @property int $employee_id
 * @property int $branch_id
 * @property int|null $company_id
 * @property int $leave_type_id
 * @property Carbon $start_date
 * @property Carbon $end_date
 * @property string $total_days
 * @property bool $is_half_day
 * @property string $reason
 * @property string|null $attachment_path
 * @property string $status
 * @property bool $is_locked_by_payroll
 * @property int|null $created_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property string|null $rejection_reason
 * @property-read LeaveType $leaveType
 * @property-read Employee|null $employee
 */
class LeaveRequest extends Model implements EnforcesApprovalSoD
{
    use HasFactory, HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PENDING_APPROVAL,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
    ];

    public const DOCUMENT_TYPE = 'leave_request';

    public const DOCUMENT_PREFIX = 'HR-LV';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'request_number',
        'employee_id',
        'branch_id',
        'company_id',
        'leave_type_id',
        'start_date',
        'end_date',
        'total_days',
        'is_half_day',
        'reason',
        'attachment_path',
        'status',
        'is_locked_by_payroll',
        'created_by',
        'approved_by',
        'approved_at',
        'rejection_reason',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'total_days' => 'decimal:2',
        'is_half_day' => 'boolean',
        'is_locked_by_payroll' => 'boolean',
        'approved_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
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
     * @return MorphMany<ApprovalRequest, $this>
     */
    public function approvalRequests(): MorphMany
    {
        return $this->morphMany(ApprovalRequest::class, 'approvable');
    }

    /**
     * SoD (#1180): pembuat dan karyawan pemohon tidak boleh menyetujui pengajuannya sendiri.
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
}
