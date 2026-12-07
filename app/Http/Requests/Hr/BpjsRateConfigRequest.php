<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Hr\Concerns\ValidatesEffectiveRange;
use App\Models\BpjsRateConfig;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi tarif BPJS (T3A-PR4, #1037).
 *
 * Satu program hanya boleh memiliki satu baris aktif per rentang tanggal (overlap dicek per `program`).
 */
class BpjsRateConfigRequest extends AuthorizedFormRequest
{
    use ValidatesEffectiveRange;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'program' => [
                $required,
                'string',
                Rule::in(['jkn', 'jht', 'jp', 'jkm', 'jkk_very_low', 'jkk_low', 'jkk_medium', 'jkk_high', 'jkk_very_high']),
            ],
            'name' => [$required, 'string', 'max:120'],
            'employer_rate_percent' => [$required, 'numeric', 'min:0', 'max:99.9999', 'regex:/^\d{1,2}(\.\d{1,4})?$/'],
            'employee_rate_percent' => [$required, 'numeric', 'min:0', 'max:99.9999', 'regex:/^\d{1,2}(\.\d{1,4})?$/'],
            'wage_cap' => ['nullable', 'numeric', 'min:0', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
            'employer_is_taxable_object' => [$required, 'boolean'],
            'employee_is_tax_deductible' => [$required, 'boolean'],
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
        /** @var BpjsRateConfig|null $current */
        $current = $this->route('bpjsRateConfig');
        $program = $this->exists('program') ? $this->input('program') : $current?->program;

        return [
            $this->effectiveRangeRule(BpjsRateConfig::class, ['program' => $program], $current),
        ];
    }
}
