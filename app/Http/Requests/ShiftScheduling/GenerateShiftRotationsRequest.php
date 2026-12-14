<?php

namespace App\Http\Requests\ShiftScheduling;

use App\Domain\Company\CompanyScopeResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Generate penugasan pola rotasi (T6D-PR5, #1395). Karyawan dibatasi ke perusahaan aktif melalui
 * penempatan (`employments.company_id`), sehingga id karyawan lintas perusahaan ditolak 422 seragam.
 */
class GenerateShiftRotationsRequest extends FormRequest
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

        return [
            'shift_pattern_id' => ['required', 'string', 'size:26'],
            'employee_ids' => ['required', 'array', 'min:1', 'max:500'],
            'employee_ids.*' => [
                'required',
                'integer',
                'bail',
                Rule::exists('employments', 'employee_id')->where(fn ($q) => $q->where('company_id', $companyId)),
            ],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ];
    }
}
