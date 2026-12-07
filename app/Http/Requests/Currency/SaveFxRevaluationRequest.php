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
     * Hanya integer positif atau string digit positif dalam rentang int64; menolak true, 2.0, "+2", 0,
     * array, dan nilai di atas PHP_INT_MAX (gagal di sini, sebelum query DB).
     */
    public static function positiveIntRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $valid = (is_int($value) && $value > 0)
                || (is_string($value)
                    && preg_match('/^[1-9]\d*\z/', $value) === 1
                    && filter_var($value, FILTER_VALIDATE_INT) !== false);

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
        // Urutan reverse_date > revaluation_date diperiksa di withValidator(), hanya bila keduanya
        // sudah lolos isCalendarDate(). Rule `after:` bawaan Laravel tidak aman untuk input array/bool.
        return [
            'branch_id' => ['bail', 'nullable', self::positiveIntRule(), 'exists:branches,id'],
            'revaluation_date' => ['bail', 'required', self::dateRule()],
            'reverse_date' => ['bail', 'nullable', self::dateRule()],
            'auto_reverse' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * Validasi lintas-field: urutan tanggal dan wajib reverse_date bila auto_reverse aktif.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $revaluationDate = $this->input('revaluation_date');
            $reverseDate = $this->input('reverse_date');
            $autoReverse = filter_var($this->input('auto_reverse'), FILTER_VALIDATE_BOOLEAN);

            $revaluationValid = is_string($revaluationDate) && self::isCalendarDate($revaluationDate);
            $reverseValid = is_string($reverseDate) && self::isCalendarDate($reverseDate);

            if ($reverseValid && $revaluationValid && $reverseDate <= $revaluationDate) {
                $validator->errors()->add('reverse_date', __('fx.revaluation_reverse_date_invalid'));
            }

            if ($autoReverse && ($reverseDate === null || $reverseDate === '')) {
                $validator->errors()->add('reverse_date', __('fx.revaluation_reverse_date_invalid'));
            }
        });
    }
}
