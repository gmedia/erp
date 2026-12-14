<?php

namespace App\Http\Requests\ShiftScheduling;

use App\Domain\Company\CompanyScopeResolver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi pembuatan pola rotasi (T6D-PR5, #1395). Shape JSON `pattern` divalidasi di sini;
 * referensi shift/cabang dibatasi ke perusahaan aktif (tanpa `exists:` tak ter-skop).
 */
class StoreShiftPatternRequest extends FormRequest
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
        $companyId = $this->activeCompanyId();

        return [
            'name' => ['required', 'string', 'max:120', Rule::unique('shift_patterns', 'name')->where('company_id', $companyId)],
            'cycle_days' => ['required', 'integer', 'min:1', 'max:366'],
            'branch_id' => ['nullable', 'integer', 'bail', Rule::exists('branches', 'id')->where(fn ($q) => $q->where('company_id', $companyId))],
            'pattern' => ['required', 'array', 'min:1'],
            'pattern.*.day' => ['required', 'integer', 'min:1', 'max:366'],
            'pattern.*.is_off' => ['required', 'boolean'],
            'pattern.*.work_shift_id' => ['nullable', 'integer', 'bail', Rule::exists('work_shifts', 'id')->where(fn ($q) => $q->where('is_active', true))],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Pola harus tepat satu entri per hari 1..cycle_days, dan hari libur tidak boleh membawa shift.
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

                ShiftPatternValidator::check(
                    $validator,
                    (int) $this->input('cycle_days'),
                    (array) $this->input('pattern', []),
                );
            },
        ];
    }

    private function activeCompanyId(): ?int
    {
        return app(CompanyScopeResolver::class)->activeOrDefaultCompanyId();
    }
}
