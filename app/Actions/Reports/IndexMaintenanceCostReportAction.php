<?php

namespace App\Actions\Reports;

use App\Actions\Reports\Concerns\HandlesReportQuery;
use App\Actions\Reports\Concerns\SumsReportTotals;
use App\Http\Requests\Reports\IndexMaintenanceCostRequest;
use App\Models\AssetMaintenance;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

class IndexMaintenanceCostReportAction
{
    use HandlesReportQuery;
    use SumsReportTotals;

    public function execute(
        IndexMaintenanceCostRequest $request,
        ?int $companyId = null,
    ): LengthAwarePaginator|Collection {
        $query = $this->buildFilteredQuery($request, $companyId);
        $this->applyMaintenanceCostReportSorting($request, $query);

        return $this->exportOrPaginate($request, $query);
    }

    /**
     * Total untuk SELURUH hasil filter (bukan hanya halaman aktif).
     *
     * @return array{as_of_date: string, totals: array<string, string>}
     */
    public function summarize(IndexMaintenanceCostRequest $request, ?int $companyId = null): array
    {
        return $this->buildReportSummary(
            $this->buildFilteredQuery($request, $companyId)->reorder(),
            ['cost'],
        );
    }

    /**
     * Menimpa versi HandlesReportQuery: aset terhapus ikut difilter, agar biayanya tidak hilang
     * saat cabang dipaksa.
     *
     * @param  Builder<AssetMaintenance>  $query
     */
    protected function applyAssetRelationIntegerFilter(
        Request $request,
        Builder $query,
        string $requestKey,
        string $column,
    ): void {
        if ($request->filled($requestKey)) {
            $query->whereHas('asset', fn ($asset) => $asset->withTrashed()->where($column, $request->integer($requestKey)));
        }
    }

    private function buildFilteredQuery(IndexMaintenanceCostRequest $request, ?int $companyId): Builder
    {
        $query = AssetMaintenance::query()->with([
            // Aset terhapus ikut dimuat; tanpa ini daftar gagal (500) membaca asset yang null.
            'asset' => fn ($asset) => $asset->withTrashed(),
            'asset.category',
            'asset.branch',
            'supplier',
        ]);

        // asset_maintenances tidak punya company_id: perusahaannya mengikuti aset.
        if ($companyId !== null) {
            $query->whereHas('asset', function ($asset) use ($companyId): void {
                CompanyQueryScope::applyColumn($asset->withTrashed(), 'assets.company_id', $companyId);
            });
        }

        $this->applyMaintenanceCostReportFilters($request, $query);

        return $query;
    }
}
