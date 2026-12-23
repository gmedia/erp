<?php

namespace App\Support\Validation;

use Closure;

/**
 * Integer positif untuk id rujukan, tanpa parser differential antara PHP dan MariaDB (#1181).
 *
 * - `rule()` (validasi): hanya int > 0 atau string digit polos `[1-9]\d{0,17}`; menolak `"+2"`, `2.0`, `true`,
 *   array, dan notasi ilmiah SEBELUM aturan `exists`.
 * - `coerce()` (guard cakupan perusahaan): kebalikannya, membaca nilai seperti MariaDB membacanya (`"+2"`, `"02"`,
 *   `"2abc"`, `2.0`, dan `true` cocok dengan sebuah id) agar rujukan lintas perusahaan ditolak 403 sebelum validasi.
 */
final class StrictPositiveInt
{
    public static function rule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $valid = (is_int($value) && $value > 0)
                || (is_string($value) && preg_match('/\A[1-9]\d{0,17}\z/', $value) === 1);

            if (! $valid) {
                $fail('validation.integer')->translate(['attribute' => str_replace('_', ' ', $attribute)]);
            }
        };
    }

    public static function coerce(mixed $value): ?int
    {
        $id = is_scalar($value) ? (int) $value : 0;

        return $id > 0 ? $id : null;
    }
}
