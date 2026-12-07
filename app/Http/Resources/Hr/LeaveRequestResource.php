<?php

namespace App\Http\Resources\Hr;

use App\Models\LeaveRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pengajuan cuti (T3A-PR3a, #1046). `ulid` adalah kunci URL publik; `id` tetap untuk FK (Rule 10).
 * Pemanggil WAJIB eager-load relasi yang dipakai (employee, branch, leaveType).
 *
 * @property LeaveRequest $resource
 *
 * @mixin LeaveRequest
 */
class LeaveRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $leave = $this->resource;

        return [
            'id' => $leave->id,
            'ulid' => $leave->ulid,
            'request_number' => $leave->request_number,
            'employee_id' => $leave->employee_id,
            'employee' => $leave->employee?->only(['id', 'name']),
            'branch_id' => $leave->branch_id,
            'branch' => $leave->branch?->only(['id', 'name']),
            'company_id' => $leave->company_id,
            'leave_type_id' => $leave->leave_type_id,
            'leave_type' => $leave->leaveType->only(['id', 'ulid', 'code', 'name', 'requires_attachment']),
            'start_date' => $leave->start_date->format('Y-m-d'),
            'end_date' => $leave->end_date->format('Y-m-d'),
            'total_days' => $leave->total_days,
            'is_half_day' => $leave->is_half_day,
            'reason' => $leave->reason,
            'attachment_path' => $leave->attachment_path,
            'status' => $leave->status,
            'is_locked_by_payroll' => $leave->is_locked_by_payroll,
            'created_by' => $leave->created_by,
            'approved_by' => $leave->approved_by,
            'approved_at' => $leave->approved_at?->toIso8601String(),
            'rejection_reason' => $leave->rejection_reason,
            'created_at' => $leave->created_at?->toIso8601String(),
            'updated_at' => $leave->updated_at?->toIso8601String(),
        ];
    }
}
