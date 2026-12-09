<?php

namespace App\Models;

use App\Contracts\EnforcesApprovalSoD;
use App\Models\Concerns\HasPublicUlid;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Pengajuan lembur karyawan dengan pengali PP 35/2021 (T3A-PR3b, #1044).
 *
 * @property int $id
 * @property string $ulid
 * @property string $request_number
 * @property int $employee_id
 * @property int $branch_id
 * @property int|null $company_id
 * @property Carbon $overtime_date
 * @property string $start_time
 * @property string $end_time
 * @property bool $is_overnight
 * @property string $day_type
 * @property int $duration_minutes
 * @property string $multiplier_hours
 * @property int $hourly_divisor_snapshot
 * @property string $reason
 * @property string $status
 * @property bool $is_locked_by_payroll
 * @property int|null $created_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property string|null $rejection_reason
 * @property-read Employee|null $employee
 *
 * @method static \Database\Factories\OvertimeRequestFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class OvertimeRequest extends Model implements EnforcesApprovalSoD
{
    use HasFactory;
    use HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'request_number',
        'employee_id',
        'branch_id',
        'company_id',
        'overtime_date',
        'start_time',
        'end_time',
        'is_overnight',
        'day_type',
        'duration_minutes',
        'multiplier_hours',
        'hourly_divisor_snapshot',
        'reason',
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
        'overtime_date' => 'date',
        'is_overnight' => 'boolean',
        'duration_minutes' => 'integer',
        'multiplier_hours' => 'string',
        'hourly_divisor_snapshot' => 'integer',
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

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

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
