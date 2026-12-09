<?php

namespace App\Http\Requests\Hr;

use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\EnforcesEmployeeScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Requests\Hr\Concerns\StrictIntegerRule;
use App\Models\AttendanceRecord;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class UpdateAttendanceRecordRequest extends FormRequest
{
    use EnforcesBranchRecordScope;
    use EnforcesEmployeeScope;
    use ResolvesBranchScope;

    /**
     * Cakupan cabang dicek SEBELUM rules validasi (anti-oracle 422 lintas cabang):
     * record cabang lain -> 404, payload yang memindahkan ke cabang lain -> 403.
     */
    public function authorize(): bool
    {
        /** @var AttendanceRecord|null $record */
        $record = $this->route('attendance_record');
        $allowedBranchId = $this->resolveBranchScope(null);

        if ($record !== null) {
            $this->ensureRecordInAllowedBranch($record->branch_id, $allowedBranchId);
        } elseif ($allowedBranchId !== null) {
            throw new NotFoundHttpException;
        }

        $targetBranchId = $this->input('branch_id');
        if ($allowedBranchId !== null && $this->has('branch_id')) {
            $this->ensureTargetBranchAllowed(is_numeric($targetBranchId) ? (int) $targetBranchId : null, $allowedBranchId);
        }

        // Karyawan pada payload harus berada di perusahaan aktif dan cabang yang diizinkan (404 sebelum
        // rules/after), juga untuk `view_all_branches`: duplicate attendance_date (422) bukan oracle lintas tenant.
        $this->abortUnlessEmployeeInTenantScope($this, $this->input('employee_id'), withBranch: true);

        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'employee_id' => ['sometimes', 'required', 'bail', StrictIntegerRule::positive(), 'exists:employees,id'],
            'branch_id' => ['sometimes', 'required', 'bail', StrictIntegerRule::positive(), 'exists:branches,id'],
            'company_id' => ['sometimes', 'nullable', 'bail', StrictIntegerRule::positive(), 'exists:companies,id'],
            'work_shift_id' => ['sometimes', 'nullable', 'integer', 'bail', 'exists:work_shifts,id'],
            'attendance_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'clock_in_at' => ['sometimes', 'nullable', 'date'],
            'clock_out_at' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'nullable', Rule::in(['present', 'late', 'absent', 'leave', 'holiday', 'half_day'])],
            'source' => ['sometimes', 'nullable', Rule::in(['web', 'mobile', 'import', 'manual'])],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * Keunikan (employee_id, attendance_date) dicek di sini memakai pasangan hasil merge
     * dengan record, bukan closure Rule::unique (yang bisa 500 pada partial PUT/array).
     */
    public function after(): array
    {
        return [
            function ($validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                /** @var AttendanceRecord|null $record */
                $record = $this->route('attendance_record');

                $employeeId = $this->input('employee_id', $record?->employee_id);
                $attendanceDate = $this->input('attendance_date', $record?->attendance_date?->format('Y-m-d'));

                if (! is_numeric($employeeId) || ! is_string($attendanceDate)) {
                    return;
                }

                $duplicate = AttendanceRecord::query()
                    ->where('employee_id', (int) $employeeId)
                    ->whereDate('attendance_date', $attendanceDate)
                    ->when($record !== null, fn ($q) => $q->whereKeyNot($record->id))
                    ->exists();

                if ($duplicate) {
                    $validator->errors()->add('attendance_date', __('hr.attendance_duplicate_date'));
                }
            },
        ];
    }
}
