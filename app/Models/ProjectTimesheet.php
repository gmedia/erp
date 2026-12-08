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
use Illuminate\Support\Carbon;

/**
 * Timesheet proyek mingguan per karyawan (T4C-PR2, #1083). Nomor `TS-YYYY-NNNNNN` dari DocumentSequence.
 *
 * @property int $id
 * @property string $ulid
 * @property string $timesheet_number
 * @property int|null $company_id
 * @property int|null $branch_id
 * @property int $employee_id
 * @property Carbon $week_start_date
 * @property Carbon $week_end_date
 * @property string $status
 * @property string $total_hours
 * @property string $total_billable_hours
 * @property string $total_cost_amount
 * @property string $total_billable_amount
 * @property int|null $labor_absorption_journal_entry_id
 * @property Carbon|null $labor_absorbed_at
 * @property string|null $notes
 * @property int|null $submitted_by
 * @property Carbon|null $submitted_at
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int|null $rejected_by
 * @property Carbon|null $rejected_at
 * @property string|null $rejection_reason
 * @property int|null $created_by
 *
 * @mixin \Eloquent
 */
class ProjectTimesheet extends Model implements EnforcesApprovalSoD
{
    use BuildsAttributeCasts, HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const DOCUMENT_TYPE = 'project_timesheet';

    public const DOCUMENT_PREFIX = 'TS';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /** @var list<string> */
    public const RESOURCE_RELATIONS = ['employee', 'branch', 'entries.project', 'entries.task'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'timesheet_number',
        'company_id',
        'branch_id',
        'employee_id',
        'week_start_date',
        'week_end_date',
        'status',
        'total_hours',
        'total_billable_hours',
        'total_cost_amount',
        'total_billable_amount',
        'notes',
        'submitted_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'created_by',
        'labor_absorption_journal_entry_id',
        'labor_absorbed_at',
    ];

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function laborAbsorptionJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'labor_absorption_journal_entry_id');
    }

    /**
     * @return HasMany<ProjectTimesheetEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(ProjectTimesheetEntry::class)->orderBy('work_date')->orderBy('id');
    }

    /**
     * Timesheet hanya boleh diubah saat masih draft atau sudah ditolak (untuk diperbaiki).
     */
    public function isEditable(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_REJECTED], true);
    }

    /**
     * SoD (#1083): pengaju dan karyawan pemilik timesheet tidak boleh menyetujuinya.
     *
     * @return list<int>
     */
    public function forbidsSelfApprovalUserIds(): array
    {
        $ids = [];

        if ($this->submitted_by !== null) {
            $ids[] = (int) $this->submitted_by;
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
            ...$this->integerCasts(['company_id', 'branch_id', 'employee_id', 'submitted_by', 'approved_by', 'rejected_by', 'created_by', 'labor_absorption_journal_entry_id']),
            ...$this->dateCasts(['week_start_date', 'week_end_date']),
            ...$this->datetimeCasts(['submitted_at', 'approved_at', 'rejected_at', 'labor_absorbed_at']),
            ...$this->decimalCasts(['total_hours', 'total_billable_hours', 'total_cost_amount', 'total_billable_amount']),
        ];
    }
}
