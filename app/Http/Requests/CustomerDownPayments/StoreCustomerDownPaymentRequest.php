<?php

namespace App\Http\Requests\CustomerDownPayments;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasSometimesArrayRules;
use App\Http\Requests\Concerns\HasSupportedCurrencyRules;
use App\Http\Requests\Concerns\ValidatesDocumentExchangeRate;
use App\Models\CustomerDownPayment;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

/**
 * Hanya kolom di sini yang boleh diisi klien. Status, nomor, total, snapshot pajak, dan `applied_amount` yang ikut
 * dikirim diabaikan.
 */
class StoreCustomerDownPaymentRequest extends AuthorizedFormRequest
{
    use HasSometimesArrayRules;
    use HasSupportedCurrencyRules;
    use ValidatesDocumentExchangeRate;

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'customer_id' => $this->withSometimes(['bail', 'required', StrictPositiveInt::rule(), 'exists:customers,id']),
            'branch_id' => $this->withSometimes(['bail', 'required', StrictPositiveInt::rule(), 'exists:branches,id']),
            'dp_date' => $this->withSometimes(['bail', 'required', 'date_format:Y-m-d']),
            'payment_method' => $this->withSometimes(['bail', 'required', 'string', Rule::in(CustomerDownPayment::PAYMENT_METHODS)]),
            'bank_account_id' => $this->withSometimes(['bail', 'required', StrictPositiveInt::rule(), 'exists:accounts,id']),
            'currency' => $this->withSometimes(['bail', 'required', ...$this->supportedCurrencyRules()]),
            ...$this->documentExchangeRateRules(),
            'amount' => $this->withSometimes(['bail', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999999.99']),
            'tax_group_id' => ['sometimes', 'bail', 'nullable', StrictPositiveInt::rule(), 'exists:tax_groups,id'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator): void {
            $this->validateDocumentExchangeRate($validator, $this->route('customerDownPayment')?->currency);
        });
    }

    protected function usesSometimes(): bool
    {
        return false;
    }
}
