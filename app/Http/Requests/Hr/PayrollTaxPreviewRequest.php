<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\AuthorizedFormRequest;
use App\Services\Hr\Pph21TerCalculator;
use Illuminate\Validation\Rule;

/**
 * Validasi simulasi pajak payroll (T3A-PR4, #1037).
 *
 * - `mode=monthly` memakai `taxable_gross`; `mode=december` memakai kolom YTD.
 * - Semua nilai uang berupa string/angka skalar non-negatif (tanpa array; tanpa float di kalkulasi).
 */
class PayrollTaxPreviewRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $decimal = ['regex:/^\d{1,16}(\.\d{1,2})?$/'];

        return [
            'mode' => ['required', Rule::in(['monthly', 'december'])],
            'as_of_date' => ['required', 'date_format:Y-m-d'],
            'ptkp_code' => [
                'required',
                'string',
                Rule::in(['TK/0', 'TK/1', 'TK/2', 'TK/3', 'K/0', 'K/1', 'K/2', 'K/3', 'K/I/0', 'K/I/1', 'K/I/2', 'K/I/3']),
            ],
            'method' => ['sometimes', Rule::in([Pph21TerCalculator::METHOD_GROSS, Pph21TerCalculator::METHOD_GROSS_UP])],

            'taxable_gross' => array_merge(['required_if:mode,monthly', 'numeric', 'min:0'], $decimal),
            'ytd_taxable_gross' => array_merge(['required_if:mode,december', 'numeric', 'min:0'], $decimal),
            'ytd_employee_jht_jp' => array_merge(['required_if:mode,december', 'numeric', 'min:0'], $decimal),
            'ytd_pph21_paid' => array_merge(['required_if:mode,december', 'numeric', 'min:0'], $decimal),
            'months_worked' => ['required_if:mode,december', 'integer', 'min:1', 'max:12'],

            'bpjs_wage' => ['sometimes', 'numeric', 'min:0', ...$decimal],
            'jkk_program' => ['sometimes', 'string', Rule::in(['jkk_very_low', 'jkk_low', 'jkk_medium', 'jkk_high', 'jkk_very_high'])],
            'participation' => ['sometimes', 'array'],
            'participation.jkn' => ['sometimes', 'boolean'],
            'participation.jht' => ['sometimes', 'boolean'],
            'participation.jp' => ['sometimes', 'boolean'],
            'participation.jkm' => ['sometimes', 'boolean'],
            'participation.jkk' => ['sometimes', 'boolean'],
        ];
    }
}
