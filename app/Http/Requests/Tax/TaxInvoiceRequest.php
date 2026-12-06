<?php

namespace App\Http\Requests\Tax;

use App\Models\TaxInvoice;

/**
 * Aturan input Faktur Pajak bersama (create, replace, nota retur).
 *
 * Identitas NPWP/NIK/NITKU bersifat nullable agar pelanggan lama (v1.4.0) tidak rusak.
 * Pola authorize/after/uniqueness/format identitas diwarisi dari AbstractTaxDocumentRequest.
 */
abstract class TaxInvoiceRequest extends AbstractTaxDocumentRequest
{
    protected function taxDocumentRouteKey(): string
    {
        return 'tax_invoice';
    }

    protected function numberField(): string
    {
        return 'tax_invoice_number';
    }

    protected function documentModelClass(): string
    {
        return TaxInvoice::class;
    }

    protected function numberTakenMessage(): string
    {
        return __('tax_invoices.number_already_used');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function commonRules(): array
    {
        return [
            'tax_invoice_number' => ['required', 'string', 'max:64'],
            'transaction_code' => ['nullable', 'string', 'max:16'],
            'tax_date' => ['required', 'date'],
            'tax_exchange_rate' => ['nullable', 'numeric', 'gt:0', 'max:999999999999.999999', 'decimal:0,6'],
            'dpp_idr' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
            'ppn_idr' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
            'ppnbm_idr' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
            'counterparty_npwp_16' => ['nullable', 'string', 'max:16'],
            'counterparty_nik' => ['nullable', 'string', 'max:16'],
            'counterparty_nitku_22' => ['nullable', 'string', 'max:22'],
            'counterparty_address' => ['nullable', 'string'],
        ];
    }
}
