<?php

namespace App\Http\Requests\Crm;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\SalesQuotations\StoreSalesQuotationRequest;

/**
 * Payload 1-click konversi peluang ke penawaran (T2C-PR3, #1009).
 *
 * Header & baris memakai aturan penawaran manual (StoreSalesQuotationRequest) agar tidak ada
 * jalur yang lebih longgar. `customer_id` tidak memakai `exists:` unscoped: keberadaan dan
 * cabang dicek di action (respons seragam untuk pemanggil branch-scoped). `branch_id`,
 * `company_id`, `currency`, `status`, dan `quotation_number` diturunkan dari peluang/sistem.
 */
class ConvertCrmOpportunityRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = (new StoreSalesQuotationRequest)->rules();

        unset(
            $rules['quotation_number'],
            $rules['customer_id'],
            $rules['branch_id'],
            $rules['company_id'],
            $rules['status'],
            $rules['currency'],
        );

        return [
            'customer_id' => ['nullable', SaveCrmOpportunityRequest::positiveIntRule()],
            ...$rules,
            // Default: tanggal hari ini (ConvertOpportunityToQuotationAction); bila dikirim tetap divalidasi.
            'quotation_date' => ['sometimes', 'nullable', 'date'],
        ];
    }
}
