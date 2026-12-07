<?php

namespace App\Http\Requests\Hr\Concerns;

use Closure;

/**
 * Aturan integer positif ketat untuk input payroll (T3A-PR5a, #1055).
 *
 * Aturan bawaan `integer` menerima boolean `true` (filter_var -> 1) dan memicu coercion ke `exists:`.
 * Closure ini hanya menerima integer positif atau string digit positif (`\A[1-9]\d*\z`): boolean,
 * array, desimal, notasi ilmiah (`1e5`), dan spasi ditolak sebelum aturan DB berjalan.
 */
final class StrictIntegerRule
{
    /**
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    public static function positive(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $valid = (is_int($value) && $value > 0)
                || (is_string($value) && preg_match('/\A[1-9]\d{0,17}\z/', $value) === 1);

            if (! $valid) {
                $fail(__('hr.payroll_invalid_integer', ['attribute' => $attribute]));
            }
        };
    }
}
