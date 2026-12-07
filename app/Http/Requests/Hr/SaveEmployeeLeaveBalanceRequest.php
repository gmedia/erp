<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\AuthorizedFormRequest;
use Closure;

/**
 * Validasi saldo cuti store & update (T3A-PR3a, #1046).
 *
 * Invariant `used + pending <= entitled + carried_over` diperiksa di controller setelah cek cabang,
 * dengan nilai saat ini sebagai fallback pada partial PUT.
 */
class SaveEmployeeLeaveBalanceRequest extends AuthorizedFormRequest
{
    private const DAYS_REGEX = '/\A\d{1,4}(\.\d{1,2})?\z/';

    /**
     * Hanya integer positif atau string digit positif tanpa tanda/spasi/desimal yang lolos.
     * Menolak true, false, 1.5, "1.5", [1], " 1" dengan 422 sebelum `exists:` dijalankan.
     */
    public static function positiveIntRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $valid = (is_int($value) && $value > 0)
                || (is_string($value) && preg_match('/\A[1-9]\d*\z/', $value) === 1);

            if (! $valid) {
                $fail(__('hr.leave_balance_invalid_id'));
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? ['required'] : ['sometimes', 'required'];
        // `null` eksplisit pada kolom NOT NULL ber-default ditolak (422), bukan SQLSTATE 1048 (500).
        $optional = ['sometimes', 'required'];

        return [
            'employee_id' => ['bail', ...$required, self::positiveIntRule(), 'exists:employees,id'],
            'leave_type_id' => ['bail', ...$required, self::positiveIntRule(), 'exists:leave_types,id'],
            'year' => ['bail', ...$required, 'integer', 'between:2000,2100'],
            'entitled_days' => ['bail', ...$optional, 'numeric', 'min:0', 'max:9999', 'regex:' . self::DAYS_REGEX],
            'carried_over_days' => ['bail', ...$optional, 'numeric', 'min:0', 'max:9999', 'regex:' . self::DAYS_REGEX],
            'used_days' => ['bail', ...$optional, 'numeric', 'min:0', 'max:9999', 'regex:' . self::DAYS_REGEX],
            'pending_days' => ['bail', ...$optional, 'numeric', 'min:0', 'max:9999', 'regex:' . self::DAYS_REGEX],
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
