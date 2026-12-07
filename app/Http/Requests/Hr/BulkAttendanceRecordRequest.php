<?php

namespace App\Http\Requests\Hr;

use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkAttendanceRecordRequest extends FormRequest
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;

    /**
     * Setiap baris harus berada di cabang scope pengguna; dicek sebelum rules (403, bukan 422).
     */
    public function authorize(): bool
    {
        $allowedBranchId = $this->resolveBranchScope(null);

        if ($allowedBranchId === null) {
            return true;
        }

        $records = $this->input('records');

        if (! is_array($records)) {
            return true;
        }

        foreach ($records as $row) {
            $branchId = is_array($row) ? ($row['branch_id'] ?? null) : null;

            // Array/objek dibiarkan ke rules (422); skalar yang bukan cabang scope -> 403.
            if (is_scalar($branchId) && (! is_numeric($branchId) || (int) $branchId !== $allowedBranchId)) {
                throw new AuthorizationException;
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
            'records.*.employee_id' => ['required', 'integer', 'bail', 'exists:employees,id'],
            'records.*.branch_id' => ['required', 'integer', 'bail', 'exists:branches,id'],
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
