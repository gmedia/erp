<?php

namespace App\Http\Requests\Intercompany;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Input mirror Customer Invoice ke draft Supplier Bill (#2310). Dokumen dirujuk lewat ULID publik.
 */
class MirrorIntercompanyCustomerInvoiceRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'customer_invoice_ulid' => ['bail', 'required', 'string', 'max:40'],
        ];
    }
}
