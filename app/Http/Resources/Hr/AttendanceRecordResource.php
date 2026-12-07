<?php

namespace App\Http\Resources\Hr;

use App\Models\AttendanceRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AttendanceRecord
 */
class AttendanceRecordResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'employee_id' => $this->employee_id,
            'employee_name' => $this->whenLoaded('employee', fn () => $this->employee->name),
            'employee_code' => $this->whenLoaded('employee', fn () => $this->employee->employee_id),
            'branch_id' => $this->branch_id,
            'branch_name' => $this->whenLoaded('branch', fn () => $this->branch->name),
            'company_id' => $this->company_id,
            'work_shift_id' => $this->work_shift_id,
            'work_shift_name' => $this->whenLoaded('workShift', fn () => $this->workShift?->name),
            'attendance_date' => $this->attendance_date->format('Y-m-d'),
            'clock_in_at' => $this->clock_in_at?->toIso8601String(),
            'clock_out_at' => $this->clock_out_at?->toIso8601String(),
            'status' => $this->status,
            'late_minutes' => $this->late_minutes,
            'early_leave_minutes' => $this->early_leave_minutes,
            'work_minutes' => $this->work_minutes,
            'source' => $this->source,
            'notes' => $this->notes,
            'is_locked_by_payroll' => $this->is_locked_by_payroll,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
