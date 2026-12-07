<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\Hr\Concerns\StrictIntegerRule;
use App\Models\Account;
use App\Support\Accounting\PostableAccountRule;
use Closure;

/**
 * Aturan validasi aksi GL payroll run: post, pay, dan reverse (T3A-PR5b, #1061).
 *
 * Dipakai lewat `Validator::make` di controller agar cakupan cabang dicek SEBELUM validasi
 * (tidak menjadi oracle lintas cabang). `bail` selalu di indeks 0; boolean dan array ditolak
 * oleh `string` / closure sebelum aturan DB berjalan.
 */
final class PayrollRunTransitionRules
{
    private const DATE_PATTERN = '/\A\d{4}-\d{2}-\d{2}\z/';

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function post(): array
    {
        return [
            'posting_date' => ['bail', 'nullable', 'string', 'regex:' . self::DATE_PATTERN, 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function pay(): array
    {
        return [
            'payment_date' => ['bail', 'required', 'string', 'regex:' . self::DATE_PATTERN, 'date_format:Y-m-d'],
            'bank_account_id' => ['bail', 'required', StrictIntegerRule::positive(), PostableAccountRule::make(), self::cashAccountRule()],
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function reverse(): array
    {
        return [
            'reversal_date' => ['bail', 'required', 'string', 'regex:' . self::DATE_PATTERN, 'date_format:Y-m-d'],
            'reason' => ['bail', 'required', 'string', 'min:3', 'max:1000'],
        ];
    }

    /**
     * Akun pembayaran harus akun aset kas/bank (`type = asset`, `is_cash_flow`).
     */
    private static function cashAccountRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $isCash = Account::query()
                ->whereKey((int) $value)
                ->where('type', 'asset')
                ->where('is_cash_flow', true)
                ->exists();

            if (! $isCash) {
                $fail(__('hr.payroll_bank_account_invalid'));
            }
        };
    }
}
