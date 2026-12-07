<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\AttendanceRecordFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Catatan absensi harian per karyawan (satu baris per employee + attendance_date).
 *
 * @property int $id
 * @property string $ulid
 * @property int $employee_id
 * @property int $branch_id
 * @property int|null $company_id
 * @property int|null $work_shift_id
 * @property Carbon $attendance_date
 * @property Carbon|null $clock_in_at
 * @property Carbon|null $clock_out_at
 * @property string $status
 * @property int $late_minutes
 * @property int $early_leave_minutes
 * @property int $work_minutes
 * @property string $source
 * @property string|null $notes
 * @property bool $is_locked_by_payroll
 * @property int|null $created_by
 * @property-read Employee $employee
 * @property-read Branch $branch
 * @property-read WorkShift|null $workShift
 *
 * @method static \Database\Factories\AttendanceRecordFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class AttendanceRecord extends Model
{
    /** @use HasFactory<AttendanceRecordFactory> */
    use HasFactory;

    use HasPublicUlid;

    public const STATUS_PRESENT = 'present';

    public const STATUS_LATE = 'late';

    public const STATUS_ABSENT = 'absent';

    public const STATUS_LEAVE = 'leave';

    public const STATUS_HOLIDAY = 'holiday';

    public const STATUS_HALF_DAY = 'half_day';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_WEB = 'web';

    public const SOURCE_MOBILE = 'mobile';

    public const SOURCE_IMPORT = 'import';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'employee_id',
        'branch_id',
        'company_id',
        'work_shift_id',
        'attendance_date',
        'clock_in_at',
        'clock_out_at',
        'status',
        'late_minutes',
        'early_leave_minutes',
        'work_minutes',
        'source',
        'notes',
        'is_locked_by_payroll',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'attendance_date' => 'date',
        'clock_in_at' => 'datetime',
        'clock_out_at' => 'datetime',
        'late_minutes' => 'integer',
        'early_leave_minutes' => 'integer',
        'work_minutes' => 'integer',
        'is_locked_by_payroll' => 'boolean',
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
     * @return BelongsTo<WorkShift, $this>
     */
    public function workShift(): BelongsTo
    {
        return $this->belongsTo(WorkShift::class);
    }
}
