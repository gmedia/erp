<?php

namespace App\Http\Requests\Concerns;

/**
 * Identitas pajak customer/supplier. Semua nullable agar data lama tetap valid.
 */
trait ValidatesPartyTaxIdentity
{
    /**
     * @return array<string, array<int, string>>
     */
    protected function partyTaxIdentityRules(): array
    {
        return [
            'npwp_16' => ['nullable', 'digits:16'],
            'nik' => ['nullable', 'digits:16'],
            'nitku_22' => ['nullable', 'digits:22'],
            'is_pkp' => ['sometimes', 'boolean'],
            'pkp_number' => ['nullable', 'string', 'max:64'],
            'pkp_registered_at' => ['nullable', 'date'],
            'tax_address' => ['nullable', 'string'],
        ];
    }
}
