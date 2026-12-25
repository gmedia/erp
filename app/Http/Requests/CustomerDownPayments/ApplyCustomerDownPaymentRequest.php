<?php

namespace App\Http\Requests\CustomerDownPayments;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Validation\StrictPositiveInt;

/**
 * Batas tanggal, sisa uang muka, dan sisa faktur diperiksa CustomerDownPaymentAllocationWorkflowAction pada baris yang
 * sudah dikunci.
 */
class ApplyCustomerDownPaymentRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'customer_invoice_id' => ['bail', 'required', StrictPositiveInt::rule(), 'exists:customer_invoices,id'],
            'amount' => ['bail', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999999.99'],
            'application_date' => ['bail', 'nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
