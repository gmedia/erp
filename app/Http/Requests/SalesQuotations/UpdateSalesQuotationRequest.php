<?php

namespace App\Http\Requests\SalesQuotations;

class UpdateSalesQuotationRequest extends AbstractSalesQuotationRequest
{
    /**
     * Pembaruan parsial: kolom header wajib hanya diperiksa bila dikirim.
     * Items tetap wajib bila dikirim ulang (sinkron penuh), tidak boleh null.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();

        $rules['customer_id'] = ['sometimes', 'integer', 'exists:customers,id'];
        $rules['branch_id'] = ['sometimes', 'integer', 'exists:branches,id'];
        $rules['quotation_date'] = ['sometimes', 'date'];
        $rules['items'] = ['sometimes', 'array', 'min:1'];

        return $rules;
    }
}
