<?php

namespace App\Actions\Concerns;

use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;

trait ExecutesConfiguredMappedIndexRequest
{
    use InteractsWithIndexRequest;

    /**
     * @param  object{applySearch: callable, applyAdvancedFilters: callable, applySorting: callable}  $filterService
     * @param  array{
     *      model_class: class-string<Model>,
     *      with: array<int, string>,
     *      search_fields: array<int, string>,
     *      filter_keys: array<int, string>,
     *      default_sort_by: string,
     *      allowed_sorts: array<int, string>,
     *      sort_map: array<string, string>
     *  }  $configuration
     * @param  (Closure(Builder): void)|null  $scope  batas wajib (mis. cabang) yang diterapkan sebelum filter request
     * @param  int|null  $companyId  perusahaan aktif (T4D-PR3b, #1121); null = tanpa batasan perusahaan
     */
    protected function executeConfiguredMappedIndexRequest(
        FormRequest $request,
        object $filterService,
        array $configuration,
        ?Closure $scope = null,
        ?int $companyId = null,
    ): LengthAwarePaginator {
        $modelClass = $configuration['model_class'];
        $query = $modelClass::query()->with($configuration['with']);

        if ($scope !== null) {
            $scope($query);
        }

        $this->scopeToCompany($query, $companyId);

        return $this->handleMappedIndexRequest(
            $request,
            $query,
            $filterService,
            $configuration['search_fields'],
            $configuration['filter_keys'],
            $configuration['default_sort_by'],
            $configuration['allowed_sorts'],
            $configuration['sort_map'],
        );
    }
}
