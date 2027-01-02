<?php

namespace App\Actions\Budgets;

use App\Models\BudgetThresholdAlert;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class IndexBudgetThresholdAlertsAction
{
    /**
     * @param  array{
     *     budget_id?: int|string|null,
     *     budget_line_id?: int|string|null,
     *     threshold_percent?: int|string|null,
     *     status?: string|null,
     *     per_page?: int|string|null,
     *     page?: int|string|null,
     * }  $filters
     */
    public function execute(array $filters, int $companyId, ?int $branchId): LengthAwarePaginator
    {
        $query = BudgetThresholdAlert::query()
            ->with(['budget', 'budgetLine.account', 'acknowledger'])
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

        $lineFilter = $filters['budget_line_id'] ?? null;

        if ($lineFilter !== null && $lineFilter !== '') {
            $query->where('budget_line_id', (int) $lineFilter);
        }

        $threshold = $filters['threshold_percent'] ?? null;

        if ($threshold !== null && $threshold !== '') {
            $query->where('threshold_percent', (int) $threshold);
        }

        $status = $filters['status'] ?? null;

        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 100);
        $page = max((int) ($filters['page'] ?? 1), 1);

        return $query
            ->orderByDesc('triggered_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }
}
