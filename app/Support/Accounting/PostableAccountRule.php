<?php

namespace App\Support\Accounting;

use App\Models\Account;
use Closure;

/**
 * Aturan validasi akun postable: akun aktif, berada di COA aktif, dan bukan induk (daun).
 * Dipakai bersama agar modul Treasury dan Admin Settings memakai definisi yang sama.
 */
final class PostableAccountRule
{
    public static function make(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
                $fail(__('account.not_postable'));

                return;
            }

            $isPostable = Account::query()
                ->whereKey($value)
                ->where('is_active', true)
                ->whereHas('coaVersion', fn ($query) => $query->where('status', 'active'))
                ->whereDoesntHave('children')
                ->exists();

            if (! $isPostable) {
                $fail(__('account.not_postable'));
            }
        };
    }
}
