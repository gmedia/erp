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
            'address' => $this->withSometimes('required|string'),
            'branch_id' => $this->withSometimes('required|exists:branches,id'),
            'category_id' => $this->withSometimes('required|exists:customer_categories,id'),
            'status' => $this->withSometimes('required|in:active,inactive'),
            'notes' => 'nullable|string',
            // Batas atas mengikuti kolom decimal(15,2).
            'credit_limit' => 'nullable|numeric|decimal:0,2|min:0|max:9999999999999.99',
            'payment_reminders_enabled' => 'sometimes|boolean',
            ...$this->partyTaxIdentityRules(),
            ...$this->customFieldRules(),
        ];
    }

    /**
     * Kolom `credit_limit` NOT NULL dan 0 berarti tanpa batas kredit. Nilai yang dikosongkan disimpan sebagai 0;
     * kunci yang tidak dikirim memakai 0 saat membuat dan tidak mengubah nilai tersimpan saat memperbarui.
     */
    protected function prepareForValidation(): void
    {
        $isExpected = ! $this->usesSometimes() || $this->has('credit_limit');

        if ($isExpected && $this->input('credit_limit') === null) {
            $this->merge(['credit_limit' => 0]);
        }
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
