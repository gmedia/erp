<?php

namespace App\Http\Requests\Hr;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkAttendanceRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'records' => ['required', 'array', 'min:1', 'max:500'],
            'records.*.employee_id' => ['required', 'integer', 'exists:employees,id'],
            'records.*.branch_id' => ['required', 'integer', 'exists:branches,id'],
            'records.*.work_shift_id' => ['nullable', 'integer', 'exists:work_shifts,id'],
            'records.*.attendance_date' => ['required', 'date_format:Y-m-d'],
            'records.*.clock_in_at' => ['nullable', 'date'],
            'records.*.clock_out_at' => ['nullable', 'date'],
            'records.*.status' => ['nullable', Rule::in(['present', 'late', 'absent', 'leave', 'holiday', 'half_day'])],
            'records.*.source' => ['nullable', Rule::in(['web', 'mobile', 'import', 'manual'])],
            'records.*.notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
