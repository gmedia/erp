<?php

namespace App\Http\Requests\Suppliers;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasCompanyUniqueRules;
use App\Http\Requests\Concerns\HasSometimesStringRules;
use App\Http\Requests\Concerns\ValidatesCustomFields;
use App\Http\Requests\Concerns\ValidatesPartyTaxIdentity;
use Illuminate\Validation\Rules\Unique;

abstract class AbstractSupplierRequest extends AuthorizedFormRequest
{
    use HasCompanyUniqueRules;
    use HasSometimesStringRules;
    use ValidatesCustomFields;
    use ValidatesPartyTaxIdentity;

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'name' => $this->withSometimes('required|string|max:255'),
            'email' => $this->emailRules(),
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string',
            'branch_id' => $this->withSometimes('required|exists:branches,id'),
            'category_id' => $this->withSometimes('required|exists:supplier_categories,id'),
            'status' => $this->withSometimes('required|in:active,inactive'),
            ...$this->partyTaxIdentityRules(),
            ...$this->customFieldRules(),
        ];
    }

    protected function customFieldEntity(): string
    {
        return 'suppliers';
    }

    abstract protected function usesSometimes(): bool;

    /**
     * @return array<int, string|Unique>
     */
    private function emailRules(): array
    {
        return [
            'nullable',
            'email',
            $this->uniqueWithinCompany('suppliers', 'email', $this->route('supplier')),
        ];
    }
}
