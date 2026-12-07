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
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class UpdatePublicHolidayRequest extends FormRequest
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;

    /**
     * Cakupan cabang dicek SEBELUM rules validasi (anti-oracle 422 lintas cabang):
     * - Libur cabang lain, atau libur nasional bagi pengguna ber-scope -> 404.
     * - Payload yang memindahkan/menjadikan nasional (branch_id null) untuk pengguna ber-scope -> 403.
     */
    public function authorize(): bool
    {
        /** @var PublicHoliday|null $holiday */
        $holiday = $this->route('public_holiday');
        $allowedBranchId = $this->resolveBranchScope(null);

        if ($holiday !== null) {
            if ($holiday->branch_id === null) {
                if ($allowedBranchId !== null) {
                    throw new NotFoundHttpException;
                }
            } else {
                $this->ensureRecordInAllowedBranch($holiday->branch_id, $allowedBranchId);
            }
        }

        if ($allowedBranchId !== null && $this->has('branch_id')) {
            $targetBranchId = $this->input('branch_id');

            // null (menjadikan nasional) dan cabang lain -> 403. Array/objek dibiarkan ke rules (422).
            if (! is_array($targetBranchId) && (! is_numeric($targetBranchId) || (int) $targetBranchId !== $allowedBranchId)) {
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
            'holiday_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'branch_id' => ['sometimes', 'nullable', 'integer', 'bail', 'exists:branches,id'],
            'company_id' => ['sometimes', 'nullable', 'integer', 'bail', 'exists:companies,id'],
            'is_national' => ['sometimes', 'nullable', 'boolean'],
            'is_cuti_bersama' => ['sometimes', 'nullable', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Keunikan (holiday_date, skop cabang) dicek memakai pasangan hasil merge dengan record
     * (partial PUT aman). Duplikat -> hr.public_holiday_duplicate.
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

                /** @var PublicHoliday|null $holiday */
                $holiday = $this->route('public_holiday');

                $holidayDate = $this->input('holiday_date', $holiday?->holiday_date?->format('Y-m-d'));
                $branchId = $this->has('branch_id') ? $this->input('branch_id') : $holiday?->branch_id;

                if (! is_string($holidayDate) || ($branchId !== null && ! is_numeric($branchId))) {
                    return;
                }

                $exists = PublicHoliday::query()
                    ->whereDate('holiday_date', $holidayDate)
                    ->whereRaw('branch_scope_key = COALESCE(?, 0)', [$branchId === null ? null : (int) $branchId])
                    ->when($holiday !== null, fn ($q) => $q->whereKeyNot($holiday->id))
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
