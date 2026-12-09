<?php

namespace App\Http\Requests\Hr;

use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\EnforcesEmployeeScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAttendanceRecordRequest extends FormRequest
{
    use EnforcesBranchRecordScope;
    use EnforcesEmployeeScope;
    use ResolvesBranchScope;

    /**
     * Cabang target POST harus berada di scope pengguna sebelum rules validasi (403, bukan 422).
     */
    public function authorize(): bool
    {
        $allowedBranchId = $this->resolveBranchScope(null);
        $targetBranchId = $this->input('branch_id');

        // Non-scalar (array/objek) dibiarkan ke rules agar menjadi 422, bukan 403.
        if ($allowedBranchId !== null && is_scalar($targetBranchId)
            && (! is_numeric($targetBranchId) || (int) $targetBranchId !== $allowedBranchId)) {
            throw new AuthorizationException;
        }

        // Karyawan pada payload harus berada di perusahaan aktif (404 sebelum rules/after), juga untuk
        // `view_all_branches`: tanpa ini duplicate attendance_date (422) menjadi oracle lintas perusahaan.
        $this->abortUnlessEmployeeInTenantScope($this, $this->input('employee_id'), withBranch: false);

        // Karyawan pada payload harus berada di cabang yang diizinkan (404 sebelum rules/after).
        $rawEmployeeId = $this->input('employee_id');
        if ($allowedBranchId !== null && ! is_bool($rawEmployeeId) && is_numeric($rawEmployeeId)) {
            $employeeBranchId = Employee::query()
                ->whereKey((int) $rawEmployeeId)
                ->first()?->currentEmployment?->branch_id;
            $this->ensureRecordInAllowedBranch($employeeBranchId, $allowedBranchId);
        }

        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'employee_id' => ['required', 'integer', 'bail', 'exists:employees,id'],
            'branch_id' => ['required', 'integer', 'bail', 'exists:branches,id'],
            'company_id' => ['nullable', 'integer', 'bail', 'exists:companies,id'],
            'work_shift_id' => ['nullable', 'integer', 'bail', 'exists:work_shifts,id'],
            'attendance_date' => ['required', 'date_format:Y-m-d'],
            'clock_in_at' => ['nullable', 'date'],
            'clock_out_at' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(['present', 'late', 'absent', 'leave', 'holiday', 'half_day'])],
            'source' => ['nullable', Rule::in(['web', 'mobile', 'import', 'manual'])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * Keunikan (employee_id, attendance_date) dicek di sini; query hanya jalan bila input scalar valid.
     */
    public function after(): array
    {
        return [
            function ($validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $employeeId = $this->input('employee_id');
                $attendanceDate = $this->input('attendance_date');

                if (! is_numeric($employeeId) || ! is_string($attendanceDate)) {
                    return;
                }

                $exists = AttendanceRecord::query()
                    ->where('employee_id', (int) $employeeId)
                    ->whereDate('attendance_date', $attendanceDate)
                    ->exists();

                if ($exists) {
                    $validator->errors()->add('attendance_date', __('hr.attendance_duplicate_date'));
                }
            },
        ];
    }
}
