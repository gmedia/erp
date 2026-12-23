<?php

namespace App\Exports;

use App\Exports\Concerns\BaseExport;
use App\Models\AssetLocation;
use Illuminate\Database\Eloquent\Builder;

class AssetLocationExport extends BaseExport
{
    public function __construct(protected readonly array $filters = [])
    {
        // Intentionally empty. Dependencies are assigned via promoted properties.
    }

    public function query(): Builder
    {
        $query = AssetLocation::query()->with(['branch', 'parent']);

        $companyId = $this->filters['company_id'] ?? null;
        $query->forCompany(is_numeric($companyId) ? (int) $companyId : null);

        $this->applySearchFilter($query, $this->filters, ['asset_locations.code', 'asset_locations.name']);
        $this->applyExactFilters($query, $this->filters, [
            'branch_id' => 'asset_locations.branch_id',
            'parent_id' => 'asset_locations.parent_id',
        ]);

        $sortBy = $this->filters['sort_by'] ?? 'created_at';
        $sortDirection = $this->normalizeSortDirection($this->filters);
        $allowedSortColumns = ['code', 'name', 'branch_id', 'parent_id', 'created_at', 'updated_at'];

        if ($sortBy === 'branch') {
            $query
                ->leftJoin('branches', 'asset_locations.branch_id', '=', 'branches.id')
                ->select('asset_locations.*')
                ->orderBy('branches.name', $sortDirection);
        } elseif ($sortBy === 'parent') {
            $query
                ->leftJoin('asset_locations as parents', 'asset_locations.parent_id', '=', 'parents.id')
                ->select('asset_locations.*')
                ->orderBy('parents.name', $sortDirection);
        } elseif (in_array($sortBy, $allowedSortColumns, true)) {
            $query->orderBy($sortBy, $sortDirection);
        }

        return $query;
    }

    /**
     * @return array<string, callable(mixed): mixed>
     */
    protected function columns(): array
    {
        return [
            'ID' => fn (AssetLocation $l): mixed => $l->id,
            'Code' => fn (AssetLocation $l): mixed => $l->code,
            'Name' => fn (AssetLocation $l): mixed => $l->name,
            'Branch' => fn (AssetLocation $l): mixed => $this->relatedAttribute($l, 'branch', 'name'),
            'Parent Location' => fn (AssetLocation $l): mixed => $this->relatedAttribute($l, 'parent', 'name'),
            'Created At' => fn (AssetLocation $l): mixed => $this->formatIso8601($l->created_at),
        ];
    }
}
