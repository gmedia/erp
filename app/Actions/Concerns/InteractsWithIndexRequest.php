<?php

namespace App\Actions\Concerns;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

trait InteractsWithIndexRequest
{
    use InteractsWithExportableQuery;
    use ScopesQueryToCompany;

    /**
     * @return array{perPage: int, page: int}
     */
    private function getPaginationParams(Request $request, int $defaultPerPage = 15): array
    {
        return [
            'perPage' => (int) $request->input('per_page', $defaultPerPage),
            'page' => (int) $request->input('page', 1),
        ];
    }

    private function handlePreparedIndexRequest(
        Request $request,
        Builder $query,
        int $defaultPerPage = 15
    ): LengthAwarePaginator {
        ['perPage' => $perPage, 'page' => $page] = $this->getPaginationParams($request, $defaultPerPage);

        $this->applyRequestIdFilter($request, $query);

        return $this->paginateIndexQuery($query, $perPage, $page);
    }

    /**
     * Filter PK eksak opsional `?id=<int positif>` untuk resolusi label AsyncSelect tanpa
     * memakai path `/{id}`. Dipasang pada query yang sudah dibatasi perusahaan/cabang oleh
     * caller (`scopeToCompany`), sehingga tidak pernah melewati isolasi tersebut.
     */
    private function applyRequestIdFilter(Request $request, Builder $query): void
    {
        // Baca InputBag langsung: `query()` adalah method call yang akan ditangkap Mockery
        // pada unit test (`Mockery::mock(Index*Request::class)`), sedangkan property `query`
        // tidak terinisialisasi pada mock sehingga `isset()` aman dan tidak memicu `__call`.
        $id = isset($request->query) ? $request->query->get('id') : null;

        if (is_string($id) && ctype_digit($id) && (int) $id > 0) {
            $query->whereKey((int) $id);
        }
    }

    private function normalizeIndexSortDirection(?string $sortDirection): string
    {
        return strtolower((string) $sortDirection) === 'asc' ? 'asc' : 'desc';
    }

    /**
     * @param  object{applySearch: callable}  $filterService
     * @param  array<int, string>  $searchFields
     */
    private function applyRequestSearch(
        Request $request,
        Builder $query,
        object $filterService,
        array $searchFields,
    ): void {
        if (! $request->filled('search')) {
            return;
        }

        $filterService->applySearch(
            $query,
            $request->string('search')->toString(),
            $searchFields,
        );
    }

    /**
     * @param  object{applySearch: callable, applyAdvancedFilters: callable}  $filterService
     * @param  array<int, string>  $searchFields
     * @param  array<int, string>  $primaryFilterKeys
     */
    private function applySearchOrPrimaryFilters(
        Request $request,
        Builder $query,
        object $filterService,
        array $searchFields,
        array $primaryFilterKeys
    ): void {
        if ($request->filled('search')) {
            $filterService->applySearch($query, $request->input('search'), $searchFields);

            return;
        }

        $filterService->applyAdvancedFilters(
            $query,
            $this->extractRequestFilters($request, $primaryFilterKeys),
        );
    }

    /**
     * @param  object{applyAdvancedFilters: callable}  $filterService
     * @param  array<int, string>  $filterKeys
     */
    private function applyRequestFilters(
        Request $request,
        Builder $query,
        object $filterService,
        array $filterKeys,
    ): void {
        $filterService->applyAdvancedFilters(
            $query,
            $this->extractRequestFilters($request, $filterKeys),
        );
    }

    /**
     * @param  object{applySorting: callable}  $filterService
     * @param  array<int, string>  $allowedSorts
     */
    private function applyIndexSorting(
        Request $request,
        Builder $query,
        object $filterService,
        string $defaultSortBy,
        array $allowedSorts,
        string $sortDirectionField = 'sort_direction'
    ): void {
        $filterService->applySorting(
            $query,
            $request->input('sort_by', $defaultSortBy),
            $this->normalizeIndexSortDirection($request->input($sortDirectionField, 'desc')),
            $allowedSorts,
        );
    }

    /**
     * @param  object{applySearch: callable, applyAdvancedFilters: callable, applySorting: callable}  $filterService
     * @param  array<int, string>  $searchFields
     * @param  array<int, string>  $primaryFilterKeys
     * @param  array<int, string>  $filterKeys
     * @param  array<int, string>  $allowedSorts
     */
    private function handleSearchOrPrimaryIndexRequest(
        Request $request,
        Builder $query,
        object $filterService,
        array $searchFields,
        array $primaryFilterKeys,
        array $filterKeys,
        string $defaultSortBy,
        array $allowedSorts
    ): LengthAwarePaginator {
        ['perPage' => $perPage, 'page' => $page] = $this->getPaginationParams($request);

        $this->applyRequestIdFilter($request, $query);
        $this->applySearchOrPrimaryFilters($request, $query, $filterService, $searchFields, $primaryFilterKeys);

        if ($filterKeys !== []) {
            $this->applyRequestFilters($request, $query, $filterService, $filterKeys);
        }

        $this->applyIndexSorting($request, $query, $filterService, $defaultSortBy, $allowedSorts);

        return $this->paginateIndexQuery($query, $perPage, $page);
    }

    /**
     * @param  object{applySearch: callable, applyAdvancedFilters: callable, applySorting: callable}  $filterService
     * @param  array<int, string>  $searchFields
     * @param  array<int, string>  $filterKeys
     * @param  array<int, string>  $allowedSorts
     */
    private function handleIndexRequest(
        Request $request,
        Builder $query,
        object $filterService,
        array $searchFields,
        array $filterKeys,
        string $defaultSortBy,
        array $allowedSorts
    ): LengthAwarePaginator {
        ['perPage' => $perPage, 'page' => $page] = $this->getPaginationParams($request);

        $this->applyRequestIdFilter($request, $query);
        $this->applyRequestSearch($request, $query, $filterService, $searchFields);
        $this->applyRequestFilters($request, $query, $filterService, $filterKeys);
        $this->applyIndexSorting($request, $query, $filterService, $defaultSortBy, $allowedSorts);

        return $this->paginateIndexQuery($query, $perPage, $page);
    }

    /**
     * @param  object{applyAdvancedFilters: callable, applySorting: callable}  $filterService
     * @param  array<int, string>  $filterKeys
     * @param  array<int, string>  $allowedSorts
     */
    private function handleFilteredIndexRequest(
        Request $request,
        Builder $query,
        object $filterService,
        array $filterKeys,
        string $defaultSortBy,
        array $allowedSorts
    ): LengthAwarePaginator {
        ['perPage' => $perPage, 'page' => $page] = $this->getPaginationParams($request);

        $this->applyRequestIdFilter($request, $query);
        $this->applyRequestFilters($request, $query, $filterService, $filterKeys);
        $this->applyIndexSorting($request, $query, $filterService, $defaultSortBy, $allowedSorts);

        return $this->paginateIndexQuery($query, $perPage, $page);
    }

    /**
     * @param  object{applySearch: callable, applyAdvancedFilters: callable, applySorting: callable}  $filterService
     * @param  array<int, string>  $searchFields
     * @param  array<int, string>  $filterKeys
     * @param  array<int, string>  $allowedSorts
     */
    private function handleIndexRequestWithOptionalPagination(
        Request $request,
        Builder $query,
        object $filterService,
        array $searchFields,
        array $filterKeys,
        string $defaultSortBy,
        array $allowedSorts,
        string $sortDirectionField = 'sort_direction'
    ): LengthAwarePaginator|Collection {
        $this->applyRequestIdFilter($request, $query);
        $this->applyRequestSearch($request, $query, $filterService, $searchFields);
        $this->applyRequestFilters($request, $query, $filterService, $filterKeys);
        $this->applyIndexSorting(
            $request,
            $query,
            $filterService,
            $defaultSortBy,
            $allowedSorts,
            $sortDirectionField,
        );

        if (! $request->filled('per_page')) {
            return $query->get();
        }

        return $query->paginate($request->integer('per_page'));
    }

    /**
     * @param  object{applySearch: callable, applyAdvancedFilters: callable, applySorting: callable}  $filterService
     * @param  array<int, string>  $searchFields
     * @param  array<int, string>  $filterKeys
     * @param  array<int, string>  $allowedSorts
     */
    private function handleIndexRequestWithOptionalExport(
        Request $request,
        Builder $query,
        object $filterService,
        array $searchFields,
        array $filterKeys,
        string $defaultSortBy,
        array $allowedSorts
    ): LengthAwarePaginator|Collection {
        ['page' => $page] = $this->getPaginationParams($request);

        $this->applyRequestIdFilter($request, $query);
        $this->applyRequestSearch($request, $query, $filterService, $searchFields);
        $this->applyRequestFilters($request, $query, $filterService, $filterKeys);
        $this->applyIndexSorting($request, $query, $filterService, $defaultSortBy, $allowedSorts);

        return $this->exportOrPaginate($request, $query, $page);
    }

    /**
     * @param  object{applySorting: callable}  $filterService
     * @param  array<int, string>  $allowedSorts
     * @param  array<string, string>  $sortMap
     */
    private function applyMappedIndexSorting(
        Request $request,
        Builder $query,
        object $filterService,
        string $defaultSortBy,
        array $allowedSorts,
        array $sortMap
    ): void {
        $sortBy = $request->string('sort_by', $defaultSortBy)->toString();

        $filterService->applySorting(
            $query,
            $sortMap[$sortBy] ?? $sortBy,
            $this->normalizeIndexSortDirection($request->string('sort_direction', 'desc')->toString()),
            $allowedSorts,
        );

        // Tie-break deterministik: banyak baris demo punya created_at identik,
        // sehingga tanpa ini urutan tampak acak antar request (W5-12).
        if ($sortBy !== 'id') {
            $query->orderBy('id', 'desc');
        }
    }

    /**
     * @param  object{applySearch: callable, applyAdvancedFilters: callable, applySorting: callable}  $filterService
     * @param  array<int, string>  $searchFields
     * @param  array<int, string>  $filterKeys
     * @param  array<int, string>  $allowedSorts
     * @param  array<string, string>  $sortMap
     */
    private function handleMappedIndexRequest(
        Request $request,
        Builder $query,
        object $filterService,
        array $searchFields,
        array $filterKeys,
        string $defaultSortBy,
        array $allowedSorts,
        array $sortMap
    ): LengthAwarePaginator {
        ['perPage' => $perPage, 'page' => $page] = $this->getPaginationParams($request);

        $this->applyRequestIdFilter($request, $query);
        $this->applyRequestSearch($request, $query, $filterService, $searchFields);
        $this->applyRequestFilters($request, $query, $filterService, $filterKeys);
        $this->applyMappedIndexSorting($request, $query, $filterService, $defaultSortBy, $allowedSorts, $sortMap);

        return $this->paginateIndexQuery($query, $perPage, $page);
    }

    private function paginateIndexQuery(Builder $query, int $perPage, int $page): LengthAwarePaginator
    {
        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * @param  array<int, string>  $filterKeys
     * @return array<string, mixed>
     */
    private function extractRequestFilters(Request $request, array $filterKeys): array
    {
        $filters = [];

        foreach ($filterKeys as $filterKey) {
            $filters[$filterKey] = $request->input($filterKey);
        }

        return $filters;
    }
}
