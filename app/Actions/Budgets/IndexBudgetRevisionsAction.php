<?php

namespace App\Actions\Budgets;

use App\Models\BudgetRevision;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class IndexBudgetRevisionsAction
{
    /**
     * @param  array{budget_id?: int|string|null, status?: string|null, per_page?: int|string|null, page?: int|string|null}  $filters
     */
    public function execute(array $filters, int $companyId, ?int $branchId): LengthAwarePaginator
    {
        $query = BudgetRevision::query()
            ->with(['budget', 'requester', 'reviewer', 'lines.account'])
            ->tap(static fn ($builder) => CompanyQueryScope::apply($builder, $companyId))
            ->when(
                $branchId !== null,
                static fn ($builder) => $builder->where(static function ($inner) use ($branchId): void {
                    $inner->whereNull('branch_id')->orWhere('branch_id', $branchId);
                }),
            );

        $budgetFilter = $filters['budget_id'] ?? null;

        if ($budgetFilter !== null && $budgetFilter !== '') {
            $query->where('budget_id', (int) $budgetFilter);
        }

        $status = $filters['status'] ?? null;

        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 100);
        $page = max((int) ($filters['page'] ?? 1), 1);

        return $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }
}
