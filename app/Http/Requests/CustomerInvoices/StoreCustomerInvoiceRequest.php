<?php

namespace App\Http\Requests\CustomerInvoices;

use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;

class StoreCustomerInvoiceRequest extends AbstractCustomerInvoiceRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            // Opsional (#2021): tanpa grup, SyncCustomerInvoiceTaxLinesAction mencari grup perusahaan yang tarifnya cocok.
            'tax_group_id' => ['bail', 'nullable', StrictPositiveInt::rule(), 'exists:tax_groups,id'],
        ];
    }

    protected function invoiceNumberUniqueRule(): string|object
    {
        return Rule::unique('customer_invoices', 'invoice_number');
    }

    protected function usesSometimes(): bool
    {
        return false;
    }
}
