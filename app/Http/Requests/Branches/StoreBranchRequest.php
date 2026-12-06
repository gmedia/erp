<?php

namespace App\Http\Requests\Branches;

use App\Http\Requests\Concerns\ValidatesBranchTaxIdentity;
use App\Http\Requests\SimpleCrudStoreRequest;

class StoreBranchRequest extends SimpleCrudStoreRequest
{
    use ValidatesBranchTaxIdentity;

    public function rules(): array
    {
        return array_merge(parent::rules(), $this->branchTaxIdentityRules());
    }
}
