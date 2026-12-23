<?php

namespace App\Actions\Branches;

use App\Actions\Concerns\SimpleCrudIndexAction;
use App\Models\Branch;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Action to retrieve paginated branches with filtering and sorting.
 */
class IndexBranchesAction extends SimpleCrudIndexAction
{
    /**
     * @param  int|null  $companyId  null = semua perusahaan
     */
    public function __construct(private readonly ?int $companyId = null) {}

    protected function createQuery(): Builder
    {
        $query = parent::createQuery();
        CompanyQueryScope::apply($query, $this->companyId);

        return $query;
    }

    protected function getModelClass(): string
    {
        return Branch::class;
    }
}
