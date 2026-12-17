<?php

namespace App\Http\Requests\PostDatedCheck;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\PostDatedCheck;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;

/**
 * Validasi pembuatan Giro Mundur (T7B1-PR4, #1585).
 *
 * `allocations` berisi baris `{customer_invoice_id|supplier_bill_id, allocated_amount}`
 * yang harus sesuai arah giro. Validasi kepemilikan perusahaan/pihak, status terbuka,
 * sisa tagihan, dan total alokasi dilakukan di PostDatedCheckService.
 */
class StorePostDatedCheckRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'direction' => ['required', 'string', Rule::in(PostDatedCheck::DIRECTIONS)],
            'branch_id' => ['sometimes', 'nullable', 'bail', StrictPositiveInt::rule(), 'exists:branches,id'],
            'customer_id' => ['sometimes', 'nullable', 'bail', StrictPositiveInt::rule(), 'exists:customers,id'],
            'supplier_id' => ['sometimes', 'nullable', 'bail', StrictPositiveInt::rule(), 'exists:suppliers,id'],
            'check_number' => ['required', 'string', 'max:64'],
            'issuer_bank_name' => ['required', 'string', 'max:120'],
            'bank_account_id' => ['sometimes', 'nullable', 'bail', StrictPositiveInt::rule(), 'exists:accounts,id'],
            'issue_date' => ['required', 'date'],
            'maturity_date' => ['required', 'date', 'after_or_equal:issue_date'],
            'currency_code' => ['sometimes', 'nullable', 'string', 'size:3', 'alpha'],
            'exchange_rate' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*' => ['array'],
            'allocations.*.customer_invoice_id' => ['nullable', 'bail', StrictPositiveInt::rule(), 'exists:customer_invoices,id'],
            'allocations.*.supplier_bill_id' => ['nullable', 'bail', StrictPositiveInt::rule(), 'exists:supplier_bills,id'],
            'allocations.*.allocated_amount' => ['required', 'numeric', 'gt:0'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $currency = $this->input('currency_code');

        if (is_string($currency)) {
            $this->merge(['currency_code' => strtoupper(trim($currency))]);
        }

        foreach (['check_number', 'issuer_bank_name'] as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $this->merge([$field => trim($value)]);
            }
        }
    }
}
