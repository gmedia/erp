<?php

namespace App\Http\Requests\ShiftScheduling;

use App\Domain\Company\CompanyScopeResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Pengajuan tukar shift baru (T6D-PR5, #1395). Pemohon dan target harus karyawan perusahaan aktif
 * dan tidak boleh sama. `company_id` diisi dari perusahaan aktif, bukan dari payload.
 */
class StoreShiftSwapRequest extends FormRequest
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
        $companyId = app(CompanyScopeResolver::class)->activeOrDefaultCompanyId();

        $employeeInCompany = fn () => Rule::exists('employments', 'employee_id')
            ->where(fn ($q) => $q->where('company_id', $companyId));

        return [
            'requester_employee_id' => ['required', 'integer', 'bail', $employeeInCompany()],
            'target_employee_id' => ['required', 'integer', 'bail', $employeeInCompany()],
            'work_date' => ['required', 'date_format:Y-m-d'],
            'requester_shift_id' => ['required', 'integer', 'bail', Rule::exists('work_shifts', 'id')->where(fn ($q) => $q->where('is_active', true))],
            // Wajib: persetujuan menukar shift; target null akan mengosongkan shift pemohon saat disetujui.
            'target_shift_id' => ['required', 'integer', 'bail', Rule::exists('work_shifts', 'id')->where(fn ($q) => $q->where('is_active', true))],
            'branch_id' => ['nullable', 'integer', 'bail', Rule::exists('branches', 'id')->where(fn ($q) => $q->where('company_id', $companyId))],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }

    /**
     * Pemohon dan target tidak boleh orang yang sama.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if ((int) $this->input('requester_employee_id') === (int) $this->input('target_employee_id')) {
                    $validator->errors()->add('target_employee_id', __('shift_scheduling.swap_same_employee'));
                }
            },
        ];
    }
}
