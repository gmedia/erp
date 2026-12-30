<?php

namespace App\Http\Requests\Accounts;

use App\Http\Requests\AuthorizedFormRequest;
use App\Services\Accounting\IncomeStatementCategoryResolver;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

abstract class AbstractAccountRequest extends AuthorizedFormRequest
{
    public function rules(): array
    {
        return [
            'coa_version_id' => ['required', 'exists:coa_versions,id'],
            'parent_id' => ['nullable', 'exists:accounts,id'],
            'code' => [
                'required',
                'string',
                'max:255',
                $this->accountCodeUniqueRule(),
            ],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:asset,liability,equity,revenue,expense'],
            'sub_type' => ['nullable', 'string', 'max:255'],
            'income_statement_category' => [
                'nullable',
                Rule::prohibitedIf(! $this->isProfitLossAccount()),
                Rule::in(IncomeStatementCategoryResolver::CATEGORIES),
            ],
            'normal_balance' => ['required', 'in:debit,credit'],
            'level' => ['required', 'integer', 'min:1'],
            'is_active' => ['boolean'],
            'is_cash_flow' => ['boolean'],
            'description' => ['nullable', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'income_statement_category.prohibited' => __('accounts.income_statement_category.profit_loss_only'),
        ];
    }

    /**
     * Akun yang berubah menjadi aset, liabilitas, atau ekuitas tidak boleh menyimpan kategori laba rugi lama.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->isProfitLossAccount() && ! $this->filled('income_statement_category')) {
            $this->merge(['income_statement_category' => null]);
        }
    }

    protected function scopedAccountCodeUniqueRule(): Unique
    {
        return Rule::unique('accounts')
            ->where(fn ($query) => $query->where('coa_version_id', $this->coa_version_id));
    }

    abstract protected function accountCodeUniqueRule(): Unique;

    private function isProfitLossAccount(): bool
    {
        return in_array($this->input('type'), IncomeStatementCategoryResolver::ACCOUNT_TYPES, true);
    }
}
