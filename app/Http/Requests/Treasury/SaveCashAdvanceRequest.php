<?php

namespace App\Http\Requests\Treasury;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi uang muka karyawan draft (T3B-PR2, #1049).
 *
 * Cabang tidak diterima dari payload: diturunkan dari karyawan (employments.is_current).
 * Nilai uang memakai regex ketat (tanpa notasi ilmiah) dan kurs eksplisit opsional.
 */
class SaveCashAdvanceRequest extends AuthorizedFormRequest
{
    private const MONEY_REGEX = 'regex:/\A\d{1,13}(\.\d{1,2})?\z/';

    private const RATE_REGEX = 'regex:/\A\d{1,12}(\.\d{1,6})?\z/';

    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate = true): array
    {
        $required = $isCreate ? 'required' : 'sometimes|required';
        // Partial PUT tidak membawa `request_date`: perbandingan dilakukan di controller terhadap nilai efektif.
        $neededDateRules = $isCreate
            ? ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:request_date']
            : ['bail', 'nullable', 'date_format:Y-m-d'];

        return [
            'employee_id' => $isCreate ? 'bail|required|integer|exists:employees,id' : 'prohibited',
            'department_id' => 'bail|nullable|integer|exists:departments,id',
            'request_date' => $required . '|date_format:Y-m-d',
            'needed_date' => $neededDateRules,
            'currency' => $isCreate ? ['bail', 'nullable', 'string', 'size:3', 'alpha', 'exists:currencies,code'] : ['bail', 'sometimes', 'string', 'size:3', 'alpha', 'exists:currencies,code'],
            'exchange_rate' => ['nullable', 'string', self::RATE_REGEX],
            'amount' => [...($isCreate ? ['required'] : ['sometimes', 'required']), 'numeric', 'min:0.01', self::MONEY_REGEX, 'max:9999999999999.99'],
            'purpose' => $required . '|string|max:2000',
        ];
    }

    /**
     * Aturan ESS: aturan create tanpa `employee_id` (diisi dari profil karyawan yang login).
     *
     * @return array<string, mixed>
     */
    public static function rulesForSelfService(): array
    {
        return [...self::rulesFor(isCreate: true), 'employee_id' => 'prohibited'];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor($this->isMethod('POST'));
    }
}
