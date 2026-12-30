<?php

namespace App\Http\Requests\Tax;

use App\Models\TaxInvoice;
use App\Support\Validation\StrictPositiveInt;

/**
 * Nota retur pembelian dari retur pemasok. Klien hanya memilih faktur asal, nomor, dan tanggal nota; DPP dan PPN
 * dihitung server.
 *
 * `original_tax_invoice_id` tidak memakai `exists:` agar id yang tidak ada dan id cabang lain sama-sama 404.
 */
class CreatePurchaseNotaReturRequest extends TaxInvoiceRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'original_tax_invoice_id' => ['bail', 'required', StrictPositiveInt::rule()],
            'tax_invoice_number' => ['required', 'string', 'max:64'],
            'tax_date' => ['required', 'date'],
        ];
    }

    /**
     * @return array{branch_id: int, direction: string, replacement_sequence: int, ignore_id: int|null}|null
     */
    protected function scopeForNumberUniqueness(): ?array
    {
        $branchId = TaxInvoice::query()->whereKey($this->integer('original_tax_invoice_id'))->value('branch_id');
        $allowedBranchId = $this->resolveBranchScope(null);

        // Faktur cabang lain dijawab 404 oleh controller, jadi nomornya tidak diperiksa di sini.
        if ($branchId === null || ($allowedBranchId !== null && (int) $branchId !== $allowedBranchId)) {
            return null;
        }

        return [
            'branch_id' => (int) $branchId,
            'direction' => TaxInvoice::DIRECTION_INPUT,
            'replacement_sequence' => 0,
            'ignore_id' => null,
        ];
    }
}
