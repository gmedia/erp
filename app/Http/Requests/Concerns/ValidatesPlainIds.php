<?php

namespace App\Http\Requests\Concerns;

use Closure;

/**
 * Menolak ID bukan numerik polos (boolean, array, notasi ilmiah, nol, negatif) sebelum aturan DB.
 * Aturan `integer` bawaan Laravel menerima `true` sebagai 1, sehingga perlu penjaga tambahan.
 */
trait ValidatesPlainIds
{
    private static function plainId(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_bool($value) || (! (is_int($value) && $value > 0) && ! (is_string($value) && preg_match('/\A[1-9]\d{0,17}\z/', $value) === 1))) {
                $fail(__('company.invalid_id', ['attribute' => $attribute]));
            }
        };
    }
}
