<?php

namespace App\Http\Requests\ShiftScheduling;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\ShiftPattern;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Ubah pola rotasi (T6D-PR5, #1395). Parsial: field yang tidak dikirim mempertahankan nilai tersimpan.
 */
class UpdateShiftPatternRequest extends FormRequest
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
        $patternId = $this->route('shift_pattern')?->id;

        return [
            'name' => ['sometimes', 'required', 'string', 'max:120', Rule::unique('shift_patterns', 'name')->where('company_id', $companyId)->ignore($patternId)],
            'cycle_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:366'],
            'branch_id' => ['nullable', 'integer', 'bail', Rule::exists('branches', 'id')->where(fn ($q) => $q->where('company_id', $companyId))],
            'pattern' => ['sometimes', 'required', 'array', 'min:1'],
            'pattern.*.day' => ['required_with:pattern', 'integer', 'min:1', 'max:366'],
            'pattern.*.is_off' => ['required_with:pattern', 'boolean'],
            'pattern.*.work_shift_id' => ['nullable', 'integer', 'bail', Rule::exists('work_shifts', 'id')->where(fn ($q) => $q->where('is_active', true))],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Bila pola atau cycle_days diubah, bentuk siklus harus konsisten (gabungan nilai baru + tersimpan).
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

                if (! $this->has('pattern') && ! $this->has('cycle_days')) {
                    return;
                }

                /** @var ShiftPattern|null $current */
                $current = $this->route('shift_pattern');

                $currentCycleDays = $current === null ? 0 : (int) $current->cycle_days;
                $currentPattern = $current === null ? [] : (array) $current->pattern;

                $cycleDays = (int) $this->input('cycle_days', $currentCycleDays);
                $pattern = $this->has('pattern') ? (array) $this->input('pattern') : $currentPattern;

                ShiftPatternValidator::check($validator, $cycleDays, $pattern);
            },
        ];
    }
}
