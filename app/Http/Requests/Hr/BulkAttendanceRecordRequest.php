<?php

namespace App\Http\Requests\Hr;

use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\EnforcesEmployeeScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Requests\Hr\Concerns\StrictIntegerRule;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkAttendanceRecordRequest extends FormRequest
{
    use EnforcesBranchRecordScope;
    use EnforcesEmployeeScope;
    use ResolvesBranchScope;

    /**
     * Setiap baris harus berada di cabang scope pengguna; dicek sebelum rules (403, bukan 422).
     */
    public function authorize(): bool
    {
        $allowedBranchId = $this->resolveBranchScope(null);
        $records = $this->input('records');

        if (! is_array($records)) {
            return true;
        }

        foreach ($records as $row) {
            $branchId = is_array($row) ? ($row['branch_id'] ?? null) : null;

            // Array/objek dibiarkan ke rules (422); skalar yang bukan cabang scope -> 403.
            if ($allowedBranchId !== null && is_scalar($branchId) && (! is_numeric($branchId) || (int) $branchId !== $allowedBranchId)) {
                throw new AuthorizationException;
            }

            // Karyawan & cabang baris harus berada di perusahaan aktif (404 sebelum rules), juga untuk
            // `view_all_branches`: cegah oracle 422 lintas perusahaan; karyawan di luar cabang scope juga 404.
            if (is_array($row)) {
                $this->abortUnlessEmployeeInTenantScope($this, $row['employee_id'] ?? null, withBranch: true);
                $this->abortUnlessPayloadBranchInTenantCompany($this, $branchId);
            }
        }

        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'records' => ['required', 'array', 'min:1', 'max:500'],
            'records.*.employee_id' => ['required', 'bail', StrictIntegerRule::positive(), 'exists:employees,id'],
            'records.*.branch_id' => ['required', 'bail', StrictIntegerRule::positive(), 'exists:branches,id'],
            'records.*.work_shift_id' => ['nullable', 'integer', 'bail', 'exists:work_shifts,id'],
            'records.*.attendance_date' => ['required', 'date_format:Y-m-d'],
            'records.*.clock_in_at' => ['nullable', 'date'],
            'records.*.clock_out_at' => ['nullable', 'date'],
            'records.*.status' => ['nullable', Rule::in(['present', 'late', 'absent', 'leave', 'holiday', 'half_day'])],
            'records.*.source' => ['nullable', Rule::in(['web', 'mobile', 'import', 'manual'])],
            'records.*.notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
