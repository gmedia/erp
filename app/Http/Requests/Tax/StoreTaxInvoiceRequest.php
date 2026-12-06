<?php

namespace App\Http\Requests\Tax;

use App\Models\CustomerInvoice;
use App\Models\SupplierBill;
use Illuminate\Validation\Rule;

/**
 * Buat Faktur Pajak normal dari CustomerInvoice (keluaran) atau SupplierBill (masukan).
 */
class StoreTaxInvoiceRequest extends TaxInvoiceRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return array_merge($this->commonRules(), [
            'source_type' => ['required', 'string', Rule::in([CustomerInvoice::class, SupplierBill::class])],
            'source_id' => ['required', 'integer', 'min:1'],
            'tax_period_month' => ['nullable', 'integer', 'between:1,12'],
            'tax_period_year' => ['nullable', 'integer', 'between:2000,2100'],
        ]);
    }
}
