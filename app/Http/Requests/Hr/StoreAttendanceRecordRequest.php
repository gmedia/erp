<?php

namespace App\Http\Requests\Hr;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAttendanceRecordRequest extends FormRequest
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
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'work_shift_id' => ['nullable', 'integer', 'exists:work_shifts,id'],
            'attendance_date' => [
                'required',
                'date_format:Y-m-d',
                Rule::unique('attendance_records', 'attendance_date')
                    ->where(fn ($query) => $query->where('employee_id', $this->input('employee_id'))),
            ],
            'clock_in_at' => ['nullable', 'date'],
            'clock_out_at' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(['present', 'late', 'absent', 'leave', 'holiday', 'half_day'])],
            'source' => ['nullable', Rule::in(['web', 'mobile', 'import', 'manual'])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
