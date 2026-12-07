<?php

namespace App\Http\Requests\Hr;

use App\Models\PublicHoliday;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePublicHolidayRequest extends FormRequest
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
        /** @var PublicHoliday|null $holiday */
        $holiday = $this->route('public_holiday');

        $branchId = $this->has('branch_id') ? $this->input('branch_id') : $holiday?->branch_id;

        return [
            'holiday_date' => [
                'sometimes',
                'required',
                'date_format:Y-m-d',
                Rule::unique('public_holidays', 'holiday_date')
                    ->ignore($holiday?->id)
                    ->where(fn ($query) => $query->whereRaw('branch_scope_key = COALESCE(?, 0)', [$branchId])),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'branch_id' => ['sometimes', 'nullable', 'integer', 'exists:branches,id'],
            'company_id' => ['sometimes', 'nullable', 'integer', 'exists:companies,id'],
            'is_national' => ['sometimes', 'nullable', 'boolean'],
            'is_cuti_bersama' => ['sometimes', 'nullable', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
