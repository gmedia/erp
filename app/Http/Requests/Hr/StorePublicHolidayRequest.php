<?php

namespace App\Http\Requests\Hr;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Models\PublicHoliday;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StorePublicHolidayRequest extends FormRequest
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;

    /**
     * Libur nasional (branch_id null) dan cabang lain hanya untuk pengguna tanpa batasan cabang.
     * Dicek sebelum rules validasi: pengguna ber-scope yang mengirim null/cabang lain -> 403.
     */
    public function authorize(): bool
    {
        $allowedBranchId = $this->resolveBranchScope(null);

        if ($allowedBranchId === null) {
            return true;
        }

        $targetBranchId = $this->input('branch_id');

        // null (libur nasional) dan cabang lain -> 403. Array/objek dibiarkan ke rules (422).
        if (! is_array($targetBranchId) && (! is_numeric($targetBranchId) || (int) $targetBranchId !== $allowedBranchId)) {
            throw new AuthorizationException;
        }

        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'holiday_date' => ['required', 'date_format:Y-m-d'],
            'name' => ['required', 'string', 'max:150'],
            'branch_id' => ['nullable', 'integer', 'bail', 'exists:branches,id'],
            'company_id' => ['nullable', 'integer', 'bail', 'exists:companies,id'],
            'is_national' => ['nullable', 'boolean'],
            'is_cuti_bersama' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Keunikan (holiday_date, skop cabang) dicek di sini agar aman terhadap input non-scalar.
     * Duplikat diberi error_code stabil (hr.public_holiday_duplicate).
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $holidayDate = $this->input('holiday_date');
                $branchId = $this->input('branch_id');

                if (! is_string($holidayDate) || ($branchId !== null && ! is_numeric($branchId))) {
                    return;
                }

                $exists = PublicHoliday::query()
                    ->whereDate('holiday_date', $holidayDate)
                    ->whereRaw('branch_scope_key = COALESCE(?, 0)', [$branchId === null ? null : (int) $branchId])
                    ->exists();

                if ($exists) {
                    $validator->errors()->add('holiday_date', 'hr.public_holiday_duplicate');
                }
            },
        ];
    }

    /**
     * Duplikat tanggal + cabang diberi error_code stabil (hr.public_holiday_duplicate).
     */
    protected function failedValidation(ValidatorContract $validator): void
    {
        if (in_array('hr.public_holiday_duplicate', $validator->errors()->get('holiday_date'), true)) {
            throw ApiErrorException::translated(422, 'hr.public_holiday_duplicate', 'hr.public_holiday_duplicate');
        }

        parent::failedValidation($validator);
    }
}
