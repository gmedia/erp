<?php

namespace App\Http\Requests\Currency;

use App\Http\Requests\AuthorizedFormRequest;
use Closure;
use DateTimeImmutable;

/**
 * Validasi bersama preview & store revaluasi kurs (T2A-PR5, #1031).
 *
 * `reverse_date` harus benar-benar setelah `revaluation_date`. `branch_id` wajib positif (null hanya
 * dari pengguna view_all_branches; pengguna bercabang dipaksa ke cabangnya di controller).
 */
class SaveFxRevaluationRequest extends AuthorizedFormRequest
{
    /**
     * Aturan tanggal ketat: format Y-m-d dan tanggal kalender valid (menolak 2026-02-31).
     */
    public static function dateRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! self::isCalendarDate($value)) {
                $fail(__('fx.revaluation_date_invalid'));
            }
        };
    }

    public static function isCalendarDate(string $value): bool
    {
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1) {
            return false;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value;
    }

    /**
     * Hanya integer positif atau string digit positif; menolak true, 2.0, "+2", 0, dan array.
     */
    public static function positiveIntRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $valid = (is_int($value) && $value > 0)
                || (is_string($value) && preg_match('/^[1-9]\d*\z/', $value) === 1);

            if (! $valid) {
                $fail(__('fx.branch_id_invalid'));
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['bail', 'nullable', self::positiveIntRule(), 'exists:branches,id'],
            'revaluation_date' => ['bail', 'required', self::dateRule()],
            'reverse_date' => ['bail', 'nullable', self::dateRule(), 'after:revaluation_date'],
            'auto_reverse' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
