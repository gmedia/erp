<?php

namespace App\Http\Requests\Tax;

use App\Models\TaxInvoice;

/**
 * Nota Retur: tertaut ke CreditNote dan menurunkan DPP/PPN faktur asal secara terdokumentasi.
 *
 * `credit_note_id` TIDAK memakai `exists:` agar ID tak ada dan ID cabang lain sama-sama
 * dijawab 404 oleh controller (tanpa oracle keberadaan lintas cabang).
 */
class CreateNotaReturRequest extends TaxInvoiceRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return array_merge($this->commonRules(), [
            'credit_note_id' => ['required', 'integer', 'min:1'],
            'dpp_idr' => ['required', 'numeric', 'gt:0', 'max:9999999999999999.99', 'decimal:0,2'],
            'ppn_idr' => ['required', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
            'ppnbm_idr' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999.99', 'decimal:0,2'],
        ]);
    }

    /**
     * Seri nota retur selalu 0; cabang & arah mengikuti Faktur Pajak asal (route).
     *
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
            'replacement_sequence' => 0,
            'ignore_id' => null,
        ];
    }
}
