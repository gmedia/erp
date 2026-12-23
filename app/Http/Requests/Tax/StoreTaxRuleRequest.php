<?php

namespace App\Http\Requests\Tax;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\ValidatesTaxRuleEffectiveRange;
use App\Models\TaxRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

/**
 * Buat aturan pajak. Kolom gerbang U6 (consultant_*) sengaja TIDAK ada di daftar rules():
 * persetujuan hanya lewat endpoint approve-u6 (mencegah bypass mass-assignment).
 */
class StoreTaxRuleRequest extends AuthorizedFormRequest
{
    use ValidatesTaxRuleEffectiveRange;

    /** @var list<string> */
    public const TAX_TYPES = ['ppn_output', 'ppn_input', 'pph_23', 'pph_4_2', 'pph_22', 'ppnbm'];

    /** @var list<string> */
    public const DPP_BASIS_TYPES = ['full_price', 'dpp_nilai_lain', 'custom_formula'];

    /**
     * Kode hanya perlu unik di dalam satu perusahaan: setiap perusahaan punya aturan sendiri dengan kode yang sama.
     */
    public static function uniqueCodeRule(Request $request): Unique
    {
        return Rule::unique('tax_rules', 'code')
            ->where('company_id', app(CompanyScopeResolver::class)->resolve($request));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'tax_group_id' => ['required', 'integer', 'exists:tax_groups,id'],
            'code' => ['required', 'string', 'max:64', self::uniqueCodeRule($this)],
            'name' => ['required', 'string', 'max:150'],
            'tax_type' => ['required', 'string', 'in:' . implode(',', self::TAX_TYPES)],
            'tax_object_code' => ['nullable', 'string', 'max:32'],
            'rate_percent' => ['required', 'numeric', 'between:0,100', 'decimal:0,4'],
            'dpp_basis_type' => ['required', 'string', 'in:' . implode(',', self::DPP_BASIS_TYPES)],
            'dpp_multiplier' => ['required', 'numeric', 'min:0', 'decimal:0,8'],
            'calculation_formula' => ['nullable', 'array'],
            'is_inclusive' => ['required', 'boolean'],
            'is_withholding' => ['required', 'boolean'],
            'is_creditable' => ['required', 'boolean'],
            'account_id' => ['required', 'integer', 'exists:accounts,id'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date'],
            'is_active' => ['required', 'boolean'],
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
        return null;
    }
}
