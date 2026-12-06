<?php

namespace App\Http\Requests\Tax;

/**
 * Ubah Faktur Pajak berstatus draft (partial PUT). Cabang, sumber, arah, dan status
 * tidak bisa diubah di sini agar rantai dokumen tetap utuh.
 */
class UpdateTaxInvoiceRequest extends TaxInvoiceRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return array_map(
            fn (array $rule): array => ['sometimes', ...array_values(array_diff($rule, ['required']))],
            $this->commonRules(),
        );
    }
}
