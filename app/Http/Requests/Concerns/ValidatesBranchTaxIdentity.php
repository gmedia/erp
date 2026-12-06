<?php

namespace App\Http\Requests\Concerns;

/**
 * Every rule is nullable so branches created before the tax columns keep validating.
 */
trait ValidatesBranchTaxIdentity
{
    protected function branchTaxIdentityRules(): array
    {
        return [
            'npwp_16' => ['nullable', 'digits:16'],
            'nitku_22' => ['nullable', 'digits:22'],
            'is_pkp' => ['sometimes', 'boolean'],
            'tax_office_code' => ['nullable', 'string', 'max:16'],
            'tax_address' => ['nullable', 'string'],
        ];
    }
}
