<?php

namespace App\Http\Requests\Intercompany;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\IntercompanyTransaction;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Validasi transaksi antar perusahaan (T4D-PR4, #1093). Setiap aturan `exists:` diawali `bail`
 * agar input array tidak pernah 500; nominal ditolak bila notasi ilmiah, negatif, nol, atau
 * melebihi presisi kolom. Kurs dokumen tidak diterima dari klien: snapshot kurs diputuskan sistem
 * saat posting. Kesamaan perusahaan dan kecocokan cabang/perusahaan diputuskan di
 * SaveIntercompanyTransactionAction (422 berkode) agar PUT parsial memakai nilai dokumen saat ini.
 */
class SaveIntercompanyTransactionRequest extends AuthorizedFormRequest
{
    private const MONEY_REGEX = 'regex:/\A\d{1,13}(\.\d{1,2})?\z/';

    /**
     * @return array<string, mixed>
     */
    public static function rulesFor(bool $isCreate): array
    {
        $required = $isCreate ? 'required' : 'sometimes';

        return [
            'source_company_id' => ['bail', $required, self::plainId(), 'integer', 'exists:companies,id'],
            'target_company_id' => ['bail', $required, self::plainId(), 'integer', 'exists:companies,id'],
            'source_branch_id' => ['bail', 'nullable', self::plainId(), 'integer', 'exists:branches,id'],
            'target_branch_id' => ['bail', 'nullable', self::plainId(), 'integer', 'exists:branches,id'],
            'transaction_type' => ['bail', $required, 'string', Rule::in(IntercompanyTransaction::TYPES)],
            'transaction_date' => [$required, 'date_format:Y-m-d'],
            'currency_id' => ['bail', $required, self::plainId(), 'integer', 'exists:currencies,id'],
            'amount' => ['bail', $required, self::MONEY_REGEX, self::positiveAmount()],
            'source_counterpart_account_id' => ['bail', 'nullable', self::plainId(), 'integer', 'exists:accounts,id'],
            'target_counterpart_account_id' => ['bail', 'nullable', self::plainId(), 'integer', 'exists:accounts,id'],
            'description' => ['nullable', 'string', 'max:2000'],
            'reference' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * Tolak bool/array/notasi non-ID sebelum aturan DB (rule `integer` menerima `true` sebagai 1).
     */
    private static function plainId(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_bool($value) || (! is_int($value) && ! (is_string($value) && preg_match('/\A[1-9]\d{0,17}\z/', $value) === 1)) || (is_int($value) && $value < 1)) {
                $fail(__('company.invalid_id', ['attribute' => $attribute]));
            }
        };
    }

    private static function positiveAmount(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_scalar($value) || bccomp((string) $value, '0', 2) <= 0) {
                $fail(__('intercompany.amount_must_be_positive'));
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor(true);
    }
}
