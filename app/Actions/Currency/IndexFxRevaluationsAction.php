<?php

namespace App\Actions\Currency;

use App\Models\FxRevaluation;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Daftar revaluasi kurs dengan filter. Cakupan cabang diterapkan pemanggil (controller) lewat $branchScope.
 */
class IndexFxRevaluationsAction
{
    /**
     * @param  array{search?: string, status?: string|null, date_from?: string|null, date_to?: string|null, per_page?: int}  $filters
     * @param  int|null  $branchScope  null = tanpa batasan cabang (pengguna view_all_branches)
     * @param  int|null  $companyId  perusahaan aktif; null = tanpa batasan perusahaan
     */
    public function execute(array $filters, ?int $branchScope, ?int $companyId = null): LengthAwarePaginator
    {
        $query = FxRevaluation::query()->with(['branch:id,name'])->latest('revaluation_date')->latest('id');

        if ($branchScope !== null) {
            $query->where('branch_id', $branchScope);
        }

        CompanyQueryScope::apply($query, $companyId);

        $this->applyFilters($query, $filters);

        $perPage = is_int($filters['per_page'] ?? null) ? $filters['per_page'] : 15;

        return $query->paginate(min(max($perPage, 1), 100));
    }

    /**
     * @param  Builder<FxRevaluation>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        $search = is_string($filters['search'] ?? null) ? trim($filters['search']) : '';

        if ($search !== '') {
            $term = '%' . addcslashes($search, '%_\\') . '%';
            $query->where(fn (Builder $inner) => $inner
                ->where('revaluation_number', 'like', $term)
                ->orWhere('notes', 'like', $term));
        }

        if (is_string($filters['status'] ?? null) && $filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }

        if (is_string($filters['date_from'] ?? null) && $filters['date_from'] !== '') {
            $query->where('revaluation_date', '>=', $filters['date_from']);
        }

        if (is_string($filters['date_to'] ?? null) && $filters['date_to'] !== '') {
            $query->where('revaluation_date', '<=', $filters['date_to']);
        }
    }
}
