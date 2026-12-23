<?php

namespace App\Http\Requests\Customers;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasCompanyUniqueRules;
use App\Http\Requests\Concerns\HasSometimesStringRules;
use App\Http\Requests\Concerns\ValidatesCustomFields;
use App\Http\Requests\Concerns\ValidatesPartyTaxIdentity;
use Illuminate\Validation\Rules\Unique;

abstract class AbstractCustomerRequest extends AuthorizedFormRequest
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
            'category_id' => $this->withSometimes('required|exists:customer_categories,id'),
            'status' => $this->withSometimes('required|in:active,inactive'),
            'notes' => 'nullable|string',
            ...$this->partyTaxIdentityRules(),
            ...$this->customFieldRules(),
        ];
    }

    protected function customFieldEntity(): string
    {
        return 'customers';
    }

    abstract protected function usesSometimes(): bool;

    /**
     * @return array<int, string|Unique>
     */
    private function emailRules(): array
    {
        return [
            ...($this->usesSometimes() ? ['sometimes'] : []),
            'required',
            'email',
            $this->uniqueWithinCompany('customers', 'email', $this->route('customer')),
        ];
    }
}
