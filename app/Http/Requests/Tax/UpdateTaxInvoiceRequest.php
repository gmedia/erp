<?php

namespace App\Http\Requests\Tax;

use App\Models\TaxInvoice;

/**
 * Ubah Faktur Pajak berstatus draft (partial PUT). Cabang, sumber, arah, dan status
 * tidak bisa diubah di sini agar rantai dokumen tetap utuh.
 *
 * Kolom NOT NULL hanya boleh `sometimes|required` (null/"" ditolak 422, bukan 500).
 * Kolom nullable boleh `sometimes|nullable`. Batas max mengikuti decimal(18,2) & decimal(18,6).
 */
class UpdateTaxInvoiceRequest extends TaxInvoiceRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'tax_invoice_number' => ['sometimes', 'required', 'string', 'max:64'],
            'tax_date' => ['sometimes', 'required', 'date'],
            'tax_exchange_rate' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:999999999999.999999', 'decimal:0,6'],
            'dpp_idr' => ['sometimes', 'required', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
            'ppn_idr' => ['sometimes', 'required', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
            'ppnbm_idr' => ['sometimes', 'required', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
            'transaction_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'counterparty_npwp_16' => ['sometimes', 'nullable', 'string'],
            'counterparty_nik' => ['sometimes', 'nullable', 'string'],
            'counterparty_nitku_22' => ['sometimes', 'nullable', 'string'],
            'counterparty_address' => ['sometimes', 'nullable', 'string'],
        ];
    }

    /**
     * Cabang & arah dokumen yang sudah ada; nomor dicek unik terhadap seri yang sama, kecuali dirinya.
     *
     * @return array{branch_id: int, direction: string, replacement_sequence: int, ignore_id: int|null}|null
     */
    protected function scopeForNumberUniqueness(): ?array
    {
        $taxInvoice = $this->route('tax_invoice');

        if (! $taxInvoice instanceof TaxInvoice) {
            return null;
        }

        return [
            'branch_id' => (int) $taxInvoice->branch_id,
            'direction' => (string) $taxInvoice->direction,
            'replacement_sequence' => (int) $taxInvoice->replacement_sequence,
            'ignore_id' => (int) $taxInvoice->getKey(),
        ];
    }
}
