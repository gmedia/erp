<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi saldo cuti store & update (T3A-PR3a, #1046).
 *
 * Invariant `used + pending <= entitled + carried_over` diperiksa di controller setelah cek cabang,
 * dengan nilai saat ini sebagai fallback pada partial PUT.
 */
class SaveEmployeeLeaveBalanceRequest extends AuthorizedFormRequest
{
    private const DAYS_REGEX = '/^\d{1,4}(\.\d{1,2})?$/';

    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? ['required'] : ['sometimes', 'required'];
        $optional = $isCreate ? ['sometimes'] : ['sometimes', 'required'];

        return [
            'employee_id' => [...$required, 'integer', 'min:1', 'exists:employees,id'],
            'leave_type_id' => [...$required, 'integer', 'min:1', 'exists:leave_types,id'],
            'year' => [...$required, 'integer', 'between:2000,2100'],
            'entitled_days' => [...$optional, 'numeric', 'min:0', 'max:9999', 'regex:' . self::DAYS_REGEX],
            'carried_over_days' => [...$optional, 'numeric', 'min:0', 'max:9999', 'regex:' . self::DAYS_REGEX],
            'used_days' => [...$optional, 'numeric', 'min:0', 'max:9999', 'regex:' . self::DAYS_REGEX],
            'pending_days' => [...$optional, 'numeric', 'min:0', 'max:9999', 'regex:' . self::DAYS_REGEX],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor($this->isMethod('POST'));
    }
}
