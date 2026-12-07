<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\PayrollComponent;
use Illuminate\Validation\Rule;

/**
 * Validasi komponen gaji (T3A-PR4, #1037).
 *
 * `code` unik, dan pada update diabaikan untuk baris itu sendiri.
 */
class PayrollComponentRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var PayrollComponent|null $current */
        $current = $this->route('payrollComponent');

        return [
            'code' => [
                $this->isMethod('post') ? 'required' : 'sometimes',
                'string',
                'max:40',
                'regex:/^[A-Z][A-Z0-9_]*$/',
                Rule::unique('payroll_components', 'code')->ignore($current?->id),
            ],
            'name' => [$this->isMethod('post') ? 'required' : 'sometimes', 'string', 'max:120'],
            'type' => [$this->isMethod('post') ? 'required' : 'sometimes', Rule::in(['earning', 'deduction', 'benefit_in_kind'])],
            'is_taxable' => ['sometimes', 'boolean'],
            'is_bpjs_kesehatan_base' => ['sometimes', 'boolean'],
            'is_bpjs_ketenagakerjaan_base' => ['sometimes', 'boolean'],
            'is_fixed_allowance' => ['sometimes', 'boolean'],
            'calculation_type' => [
                $this->isMethod('post') ? 'required' : 'sometimes',
                Rule::in(['fixed', 'overtime', 'prorated', 'manual']),
            ],
            'gl_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
