<?php

namespace App\Http\Requests\Tax;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\ValidatesTaxRuleEffectiveRange;
use App\Models\TaxRule;
use Illuminate\Contracts\Validation\Validator;

/**
 * Ubah aturan pajak (partial PUT). Field kolom NOT NULL memakai `sometimes` tanpa `nullable`,
 * sehingga null eksplisit ditolak. Persetujuan U6 tidak bisa diubah lewat sini.
 */
class UpdateTaxRuleRequest extends AuthorizedFormRequest
{
    use ValidatesTaxRuleEffectiveRange;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        /** @var TaxRule $rule */
        $rule = $this->route('tax_rule');

        return [
            'tax_group_id' => ['sometimes', 'required', 'integer', 'exists:tax_groups,id'],
            'code' => ['sometimes', 'required', 'string', 'max:64', StoreTaxRuleRequest::uniqueCodeRule($this)->ignore($rule->id)],
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'tax_type' => ['sometimes', 'required', 'string', 'in:' . implode(',', StoreTaxRuleRequest::TAX_TYPES)],
            'tax_object_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            'rate_percent' => ['sometimes', 'required', 'numeric', 'between:0,100', 'decimal:0,4'],
            'dpp_basis_type' => ['sometimes', 'required', 'string', 'in:' . implode(',', StoreTaxRuleRequest::DPP_BASIS_TYPES)],
            'dpp_multiplier' => ['sometimes', 'required', 'numeric', 'min:0', 'decimal:0,8'],
            'calculation_formula' => ['sometimes', 'nullable', 'array'],
            'is_inclusive' => ['sometimes', 'required', 'boolean'],
            'is_withholding' => ['sometimes', 'required', 'boolean'],
            'is_creditable' => ['sometimes', 'required', 'boolean'],
            'account_id' => ['sometimes', 'required', 'integer', 'exists:accounts,id'],
            'effective_from' => ['sometimes', 'required', 'date'],
            'effective_to' => ['sometimes', 'nullable', 'date'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->validateTaxRuleEffectiveRange($validator)];
    }

    protected function taxRuleForValidation(): ?TaxRule
    {
        /** @var TaxRule $rule */
        $rule = $this->route('tax_rule');

        return $rule;
    }
}
