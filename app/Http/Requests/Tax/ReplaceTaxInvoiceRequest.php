<?php

namespace App\Http\Requests\Tax;

/**
 * Faktur Pengganti: nomor seri baru dan angka DPP/PPN pengganti wajib diisi eksplisit.
 */
class ReplaceTaxInvoiceRequest extends TaxInvoiceRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return array_merge($this->commonRules(), [
            'dpp_idr' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'ppn_idr' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
        ]);
    }
}
