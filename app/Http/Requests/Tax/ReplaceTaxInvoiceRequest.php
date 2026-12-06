<?php

namespace App\Http\Requests\Tax;

use App\Models\TaxInvoice;

/**
 * Faktur Pengganti: nomor seri baru dan angka DPP/PPN pengganti wajib diisi eksplisit.
 * Urutan pengganti = replacement_sequence asal + 1, sehingga pengganti ke-2+ tetap sah.
 */
class ReplaceTaxInvoiceRequest extends TaxInvoiceRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return array_merge($this->commonRules(), [
            'dpp_idr' => ['required', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
            'ppn_idr' => ['required', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
        ]);
    }

    /**
     * @return array{branch_id: int, direction: string, replacement_sequence: int, ignore_id: int|null}|null
     */
    protected function scopeForNumberUniqueness(): ?array
    {
        $original = $this->route('tax_invoice');

        if (! $original instanceof TaxInvoice) {
            return null;
        }

        return [
            'branch_id' => (int) $original->branch_id,
            'direction' => (string) $original->direction,
            'replacement_sequence' => (int) $original->replacement_sequence + 1,
            'ignore_id' => null,
        ];
    }
}
