<?php

namespace App\Http\Requests\Consolidation;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\ValidatesPlainIds;
use Closure;

/**
 * Validasi menjalankan konsolidasi (T4D-PR5, #1098). Setiap `exists:` diawali `bail`; kurs override
 * ditolak bila notasi ilmiah, nol/negatif, atau melebihi presisi 6 desimal. Kunci `rate_overrides`
 * adalah id perusahaan (numerik).
 */
class RunConsolidationRequest extends AuthorizedFormRequest
{
    use ValidatesPlainIds;

    private const RATE_REGEX = 'regex:/\A\d{1,12}(\.\d{1,6})?\z/';

    private static function positiveRate(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && bccomp($value, '0', 6) <= 0) {
                $fail(__('consolidation.rate_must_be_positive'));
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rateRules = ['bail', 'nullable', 'string', self::RATE_REGEX, self::positiveRate()];

        return [
            'parent_company_id' => ['bail', 'required', self::plainId(), 'exists:companies,id'],
            'fiscal_year_id' => ['bail', 'required', self::plainId(), 'exists:fiscal_years,id'],
            'as_of_date' => ['bail', 'required', 'date_format:Y-m-d'],
            'reporting_currency_id' => ['bail', 'required', self::plainId(), 'exists:currencies,id'],
            'book_code' => ['nullable', 'string', 'max:24'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'rate_overrides' => ['nullable', 'array'],
            'rate_overrides.*' => ['array'],
            'rate_overrides.*.closing_rate' => $rateRules,
            'rate_overrides.*.average_rate' => $rateRules,
            'rate_overrides.*.historical_rate' => $rateRules,
        ];
    }
}
