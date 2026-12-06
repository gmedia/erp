<?php

namespace App\Http\Requests\Tax;

/**
 * Nota Retur: tertaut ke CreditNote dan menurunkan DPP/PPN faktur asal secara terdokumentasi.
 */
class CreateNotaReturRequest extends TaxInvoiceRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return array_merge($this->commonRules(), [
            'credit_note_id' => ['required', 'integer', 'exists:credit_notes,id'],
            'dpp_idr' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'ppn_idr' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
        ]);
    }
}
