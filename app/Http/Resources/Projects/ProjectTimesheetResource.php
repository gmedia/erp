<?php

namespace App\Http\Resources\Projects;

use App\Models\ProjectTimesheet;
use App\Models\ProjectTimesheetEntry;
use App\Support\Projects\ProjectTimesheetHrmValidator;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Timesheet proyek (T4C-PR2, #1083). Pemanggil WAJIB eager-load `ProjectTimesheet::RESOURCE_RELATIONS`.
 * JSON memuat `id` + `ulid`; FK tetap id numerik.
 *
 * @property ProjectTimesheet $resource
 *
 * @mixin ProjectTimesheet
 */
class ProjectTimesheetResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $sheet = $this->resource;
        $entries = $sheet->relationLoaded('entries') ? $sheet->entries : collect();

        $warnings = $entries
            ->filter(fn (ProjectTimesheetEntry $entry): bool => $entry->attendance_warning !== null)
            ->map(fn (ProjectTimesheetEntry $entry): array => [
                'work_date' => $entry->work_date->toDateString(),
                'code' => $entry->attendance_warning,
                'message' => ProjectTimesheetHrmValidator::warningMessage((string) $entry->attendance_warning, $entry->work_date->toDateString()),
            ])
            ->unique('work_date')
            ->values()
            ->all();

        return [
            'id' => $sheet->id,
            'ulid' => $sheet->ulid,
            'timesheet_number' => $sheet->timesheet_number,
            'company_id' => $sheet->company_id,
            'branch_id' => $sheet->branch_id,
            'branch' => $sheet->branch?->only(['id', 'name']),
            'employee_id' => $sheet->employee_id,
            'employee' => $sheet->employee?->only(['id', 'name']),
            'week_start_date' => $sheet->week_start_date->toDateString(),
            'week_end_date' => $sheet->week_end_date->toDateString(),
            'status' => $sheet->status,
            'total_hours' => $sheet->total_hours,
            'total_billable_hours' => $sheet->total_billable_hours,
            'total_cost_amount' => $sheet->total_cost_amount,
            'total_billable_amount' => $sheet->total_billable_amount,
            'notes' => $sheet->notes,
            'labor_absorption_journal_entry_id' => $sheet->labor_absorption_journal_entry_id,
            'labor_absorbed_at' => $sheet->labor_absorbed_at?->toIso8601String(),
            'submitted_by' => $sheet->submitted_by,
            'submitted_at' => $sheet->submitted_at?->toIso8601String(),
            'approved_by' => $sheet->approved_by,
            'approved_at' => $sheet->approved_at?->toIso8601String(),
            'rejected_by' => $sheet->rejected_by,
            'rejected_at' => $sheet->rejected_at?->toIso8601String(),
            'rejection_reason' => $sheet->rejection_reason,
            'entries' => $entries->map(fn (ProjectTimesheetEntry $entry): array => [
                'id' => $entry->id,
                'project_id' => $entry->project_id,
                'project' => $entry->relationLoaded('project') ? $entry->project?->only(['id', 'ulid', 'project_number', 'name']) : null,
                'project_task_id' => $entry->project_task_id,
                'task' => $entry->relationLoaded('task') ? $entry->task?->only(['id', 'ulid', 'code', 'name']) : null,
                'attendance_record_id' => $entry->attendance_record_id,
                'work_date' => $entry->work_date->toDateString(),
                'hours' => $entry->hours,
                'is_billable' => (bool) $entry->is_billable,
                'hourly_cost_rate' => $entry->hourly_cost_rate,
                'hourly_bill_rate' => $entry->hourly_bill_rate,
                'cost_amount' => $entry->cost_amount,
                'billable_amount' => $entry->billable_amount,
                'customer_invoice_id' => $entry->customer_invoice_id,
                'attendance_warning' => $entry->attendance_warning,
                'description' => $entry->description,
            ])->values()->all(),
            'attendance_warnings' => $warnings,
            'created_by' => $sheet->created_by,
            'created_at' => $sheet->created_at?->toIso8601String(),
            'updated_at' => $sheet->updated_at?->toIso8601String(),
        ];
    }
}
