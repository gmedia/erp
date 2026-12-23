<?php

namespace App\Exports\Concerns;

use App\Actions\Concerns\TransactionMappedIndexConfigurations;
use App\Support\Company\CompanyQueryScope;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

trait InteractsWithExportFilters
{
    /**
     * Kolom urutan default ekspor bila pengguna tidak memilih sort (mis. tanggal, nomor dokumen).
     * Export yang butuh urutan wajar meng-override properti ini; default kosong = hanya id.
     *
     * @var array<int, string>
     */
    protected array $defaultSortColumns = [];

    /**
     * @return array<int, array<string, array<string, bool>>>
     */
    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<int, string>  $columns
     */
    protected function applySearchFilter(Builder $query, array $filters, array $columns): void
    {
        // Bukan empty(): pencarian tepat `0` tetap harus menyaring.
        if (blank($filters['search'] ?? null)) {
            return;
        }

        $search = (string) $filters['search'];
        $query->where(function (Builder $builder) use ($search, $columns): void {
            foreach ($columns as $column) {
                $builder->orWhere($column, 'like', "%{$search}%");
            }
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<int, string>  $searchColumns
     * @param  array<string, string>  $exactFilters
     * @param  array<string, array{from: string, to: string}>  $dateRangeFilters
     * @param  array<int, string>  $allowedSortColumns
     */
    protected function applyConfiguredFilters(
        Builder $query,
        array $filters,
        array $searchColumns,
        array $exactFilters = [],
        array $dateRangeFilters = [],
        array $allowedSortColumns = []
    ): void {
        $this->applyCompanyFilter($query, $filters);
        $this->applySearchFilter($query, $filters, $searchColumns);
        $this->applyExactFilters($query, $filters, $exactFilters);
        $this->applyDateRangeFilters($query, $filters, $dateRangeFilters);
        $this->applySorting($query, $filters, $allowedSortColumns);
    }

    /**
     * Pencarian, filter, dan urutan memakai service serta kolom milik daftar di layar, sehingga isi dan
     * urutan berkas sama dengan daftar (#1934). Urutan bawaan ekspor hanya berlaku tanpa `sort_by` yang sah.
     *
     * @param  array<string, mixed>  $filters
     * @param  object{applySearch: callable, applyAdvancedFilters: callable, applySorting: callable}  $filterService
     * @param  array<int, string>  $searchFields
     * @param  array<int, string>  $allowedSorts
     * @param  array<string, string>  $sortMap
     */
    protected function applyListFilters(
        Builder $query,
        array $filters,
        object $filterService,
        array $searchFields,
        array $allowedSorts,
        array $sortMap = []
    ): void {
        $this->applyCompanyFilter($query, $filters);

        if (filled($filters['search'] ?? null)) {
            $filterService->applySearch($query, (string) $filters['search'], $searchFields);
        }

        $filterService->applyAdvancedFilters($query, $filters);

        $sortBy = (string) ($filters['sort_by'] ?? '');
        $sortColumn = $sortMap[$sortBy] ?? $sortBy;

        if (in_array($sortColumn, $allowedSorts, true)) {
            $filterService->applySorting($query, $sortColumn, $this->normalizeSortDirection($filters), $allowedSorts);

            return;
        }

        $this->applySorting($query, $filters, $allowedSorts);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  object{applySearch: callable, applyAdvancedFilters: callable, applySorting: callable}  $filterService
     * @param  string  $configurationKey  key di TransactionMappedIndexConfigurations
     */
    protected function applyTransactionListFilters(
        Builder $query,
        array $filters,
        object $filterService,
        string $configurationKey
    ): void {
        $configuration = TransactionMappedIndexConfigurations::for($configurationKey);

        $this->applyListFilters(
            $query,
            $filters,
            $filterService,
            $configuration['search_fields'],
            $configuration['allowed_sorts'],
            $configuration['sort_map'],
        );
    }

    /**
     * Batas perusahaan aktif (T4D-PR3b, #1121). Diisi server lewat `$scopeFilters`, bukan input request.
     *
     * @param  array<string, mixed>  $filters
     */
    protected function applyCompanyFilter(Builder $query, array $filters): void
    {
        if (isset($filters['company_id']) && $filters['company_id'] !== '') {
            CompanyQueryScope::apply($query, (int) $filters['company_id']);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, string>  $map
     */
    protected function applyExactFilters(Builder $query, array $filters, array $map): void
    {
        foreach ($map as $filterKey => $column) {
            if (! empty($filters[$filterKey])) {
                $query->where($column, $filters[$filterKey]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, string>  $map
     */
    protected function applyPresentFilters(Builder $query, array $filters, array $map): void
    {
        foreach ($map as $filterKey => $column) {
            if (array_key_exists($filterKey, $filters) && $filters[$filterKey] !== '') {
                $query->where($column, $filters[$filterKey]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, array{from: string, to: string}>  $map
     */
    protected function applyDateRangeFilters(Builder $query, array $filters, array $map): void
    {
        foreach ($map as $column => $rangeKeys) {
            if (! empty($filters[$rangeKeys['from']])) {
                $query->whereDate($column, '>=', $filters[$rangeKeys['from']]);
            }

            if (! empty($filters[$rangeKeys['to']])) {
                $query->whereDate($column, '<=', $filters[$rangeKeys['to']]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<int, string>  $allowedSortColumns
     */
    protected function applySorting(Builder $query, array $filters, array $allowedSortColumns): void
    {
        $sortBy = (string) ($filters['sort_by'] ?? '');
        $sortDirection = $this->normalizeSortDirection($filters);

        if ($sortBy !== '' && in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortDirection);

            return;
        }

        // Tanpa sort valid dari filter: urutan default deterministik (kolom default, lalu id).
        $defaults = $this->defaultSortColumns;

        if ($defaults === []) {
            if (in_array('created_at', $allowedSortColumns, true)) {
                $query->orderBy('created_at', $sortDirection);
            }

            return;
        }

        foreach ($defaults as $column) {
            $query->orderBy($column, 'asc');
        }

        $query->orderBy($query->getModel()->getQualifiedKeyName(), 'asc');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    protected function normalizeSortDirection(array $filters): string
    {
        return strtolower((string) ($filters['sort_direction'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
    }

    /**
     * @param  array<string, callable(mixed): mixed>  $columns
     * @return array<int, string>
     */
    protected function exportHeadings(array $columns): array
    {
        return array_keys($columns);
    }

    /**
     * @param  array<string, callable(mixed): mixed>  $columns
     * @return array<int, mixed>
     */
    protected function mapExportRow(mixed $row, array $columns): array
    {
        return array_values(array_map(
            static fn (callable $resolver): mixed => $resolver($row),
            $columns,
        ));
    }

    protected function relatedAttribute(Model $model, string $relation, string $attribute): mixed
    {
        $related = $model->getRelationValue($relation);

        if (! $related instanceof Model) {
            return null;
        }

        return $related->getAttribute($attribute);
    }

    protected function formatDateValue(mixed $value, string $format): ?string
    {
        if (! $value instanceof DateTimeInterface) {
            return null;
        }

        return $value->format($format);
    }

    protected function formatIso8601(mixed $value): ?string
    {
        return $this->formatDateValue($value, DateTimeInterface::ATOM);
    }
}
