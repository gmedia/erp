<?php

namespace App\Http\Requests\Branches;

use App\Http\Requests\Concerns\HasCompanyUniqueRules;
use App\Http\Requests\Concerns\ValidatesBranchTaxIdentity;
use App\Http\Requests\SimpleCrudUpdateRequest;
use App\Support\Concurrency\StaleRecordGuard;
use Illuminate\Validation\Rules\Unique;

class UpdateBranchRequest extends SimpleCrudUpdateRequest
{
    use HasCompanyUniqueRules;
    use ValidatesBranchTaxIdentity;

    public function rules(): array
    {
        // Opsional: klien antrean offline mengirim updated_at terakhir yang dilihatnya (#1368).
        return array_merge(
            parent::rules(),
            $this->branchTaxIdentityRules(),
            [StaleRecordGuard::FIELD => ['sometimes', 'nullable', 'date']],
        );
    }

    protected function uniqueNameRule(): Unique
    {
        return $this->uniqueWithinCompany('branches', 'name', $this->route('branch'));
    }
}
