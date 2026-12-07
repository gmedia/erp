<?php

namespace App\Http\Requests\Hr;

use App\Models\AttendanceRecord;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAttendanceRecordRequest extends FormRequest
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
        /** @var AttendanceRecord|null $record */
        $record = $this->route('attendance_record');

        $employeeId = $this->input('employee_id', $record?->employee_id);

        return [
            'employee_id' => ['sometimes', 'required', 'integer', 'exists:employees,id'],
            'branch_id' => ['sometimes', 'required', 'integer', 'exists:branches,id'],
            'company_id' => ['sometimes', 'nullable', 'integer', 'exists:companies,id'],
            'work_shift_id' => ['sometimes', 'nullable', 'integer', 'exists:work_shifts,id'],
            'attendance_date' => [
                'sometimes',
                'required',
                'date_format:Y-m-d',
                Rule::unique('attendance_records', 'attendance_date')
                    ->ignore($record?->id)
                    ->where(fn ($query) => $query->where('employee_id', $employeeId)),
            ],
            'clock_in_at' => ['sometimes', 'nullable', 'date'],
            'clock_out_at' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'nullable', Rule::in(['present', 'late', 'absent', 'leave', 'holiday', 'half_day'])],
            'source' => ['sometimes', 'nullable', Rule::in(['web', 'mobile', 'import', 'manual'])],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
