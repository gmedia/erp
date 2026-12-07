<?php

namespace App\Http\Requests\Hr;

use App\Exceptions\ApiErrorException;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePublicHolidayRequest extends FormRequest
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
        return [
            'holiday_date' => [
                'required',
                'date_format:Y-m-d',
                Rule::unique('public_holidays', 'holiday_date')->where(
                    fn ($query) => $query->whereRaw(
                        'branch_scope_key = COALESCE(?, 0)',
                        [$this->input('branch_id')],
                    ),
                ),
            ],
            'name' => ['required', 'string', 'max:150'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'is_national' => ['nullable', 'boolean'],
            'is_cuti_bersama' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Duplikat tanggal + cabang diberi error_code stabil (hr.public_holiday_duplicate).
     */
    protected function failedValidation(Validator $validator): void
    {
        $failedRules = $validator->failed()['holiday_date'] ?? [];

        if (array_key_exists('Unique', $failedRules)) {
            throw ApiErrorException::translated(422, 'hr.public_holiday_duplicate', 'hr.public_holiday_duplicate');
        }

        parent::failedValidation($validator);
    }
}
