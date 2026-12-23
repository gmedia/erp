<?php

namespace App\Http\Requests\Branches;

use App\Http\Requests\Concerns\HasCompanyUniqueRules;
use App\Http\Requests\Concerns\ValidatesBranchTaxIdentity;
use App\Http\Requests\SimpleCrudStoreRequest;
use Illuminate\Validation\Rules\Unique;

class StoreBranchRequest extends SimpleCrudStoreRequest
{
    use HasCompanyUniqueRules;
    use ValidatesBranchTaxIdentity;

    public function rules(): array
    {
        return array_merge(parent::rules(), $this->branchTaxIdentityRules());
    }

    protected function uniqueNameRule(): Unique
    {
        return $this->uniqueWithinCompany('branches', 'name');
    }
}
