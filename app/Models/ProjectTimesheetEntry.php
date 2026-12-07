<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Baris jam kerja timesheet proyek dengan snapshot tarif (T4C-PR2, #1083).
 *
 * @property int $id
 * @property int $project_timesheet_id
 * @property int $project_id
 * @property int|null $project_task_id
 * @property int|null $attendance_record_id
 * @property Carbon $work_date
 * @property string $hours
 * @property bool $is_billable
 * @property string $hourly_cost_rate
 * @property string $hourly_bill_rate
 * @property string $cost_amount
 * @property string $billable_amount
 * @property int|null $customer_invoice_id
 * @property string|null $attendance_warning
 * @property string|null $description
 *
 * @mixin \Eloquent
 */
class ProjectTimesheetEntry extends Model
{
    use BuildsAttributeCasts;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'project_timesheet_id',
        'project_id',
        'project_task_id',
        'attendance_record_id',
        'work_date',
        'hours',
        'is_billable',
        'hourly_cost_rate',
        'hourly_bill_rate',
        'cost_amount',
        'billable_amount',
        'customer_invoice_id',
        'attendance_warning',
        'description',
    ];

    /**
     * @return BelongsTo<ProjectTimesheet, $this>
     */
    public function timesheet(): BelongsTo
    {
        return $this->belongsTo(ProjectTimesheet::class, 'project_timesheet_id');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<ProjectTask, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(ProjectTask::class, 'project_task_id');
    }

    /**
     * @return BelongsTo<AttendanceRecord, $this>
     */
    public function attendanceRecord(): BelongsTo
    {
        return $this->belongsTo(AttendanceRecord::class);
    }

    /**
     * @return BelongsTo<CustomerInvoice, $this>
     */
    public function customerInvoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class);
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts(['project_timesheet_id', 'project_id', 'project_task_id', 'attendance_record_id', 'customer_invoice_id']),
            ...$this->dateCasts(['work_date']),
            ...$this->booleanCasts(['is_billable']),
            ...$this->decimalCasts(['hours', 'hourly_cost_rate', 'hourly_bill_rate', 'cost_amount', 'billable_amount']),
        ];
    }
}
