<?php

namespace App\Http\Requests\Consolidation;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\ValidatesPlainIds;
use App\Models\ConsolidationElimination;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Validasi eliminasi manual (T4D-PR5, #1098): jurnal dua sisi seimbang (satu nominal, akun debit
 * dan kredit berbeda yang ada di COA), nominal > 0 tanpa notasi ilmiah dan maksimal 2 desimal.
 */
class StoreConsolidationEliminationRequest extends AuthorizedFormRequest
{
    use ValidatesPlainIds;

    private const MONEY_REGEX = 'regex:/\A\d{1,13}(\.\d{1,2})?\z/';

    private static function positiveAmount(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_scalar($value) || is_bool($value) || bccomp((string) $value, '0', 2) <= 0) {
                $fail(__('consolidation.amount_must_be_positive'));
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'elimination_type' => ['bail', 'required', 'string', Rule::in(ConsolidationElimination::MANUAL_TYPES)],
            'debit_account_code' => ['bail', 'required', 'string', 'max:30', 'exists:accounts,code'],
            'credit_account_code' => ['bail', 'required', 'string', 'max:30', 'different:debit_account_code', 'exists:accounts,code'],
            'amount' => ['bail', 'required', self::MONEY_REGEX, self::positiveAmount()],
            'source_company_id' => ['bail', 'nullable', self::plainId(), 'exists:companies,id'],
            'target_company_id' => ['bail', 'nullable', self::plainId(), 'exists:companies,id'],
            'description' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
