<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Hr\Concerns\ValidatesEffectiveRange;
use App\Models\Pph21PtkpConfig;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi konfigurasi PTKP & Biaya Jabatan (T3A-PR4, #1037).
 *
 * Kode PTKP unik per rentang tanggal berlaku (dicek overlap per `ptkp_code`).
 */
class Pph21PtkpConfigRequest extends AuthorizedFormRequest
{
    use ValidatesEffectiveRange;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'ptkp_code' => [
                $required,
                'string',
                'max:10',
                Rule::in(['TK/0', 'TK/1', 'TK/2', 'TK/3', 'K/0', 'K/1', 'K/2', 'K/3', 'K/I/0', 'K/I/1', 'K/I/2', 'K/I/3']),
            ],
            'ter_category' => [$required, Rule::in(['A', 'B', 'C'])],
            'annual_ptkp_amount' => [$required, 'numeric', 'min:0', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'biaya_jabatan_rate_percent' => ['sometimes', 'numeric', 'min:0', 'max:99.9999', 'regex:/^\d{1,2}(\.\d{1,4})?$/'],
            'biaya_jabatan_monthly_cap' => ['sometimes', 'numeric', 'min:0', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
            'biaya_jabatan_annual_cap' => ['sometimes', 'numeric', 'min:0', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
            'effective_from' => [$required, 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        /** @var Pph21PtkpConfig|null $current */
        $current = $this->route('pph21PtkpConfig');
        $code = $this->exists('ptkp_code') ? $this->input('ptkp_code') : $current?->ptkp_code;

        return [
            $this->effectiveRangeRule(Pph21PtkpConfig::class, ['ptkp_code' => $code], $current),
        ];
    }
}
