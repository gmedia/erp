<?php

namespace App\Actions\Assets;

use App\Actions\Concerns\InteractsWithIndexRequest;
use App\Actions\Reports\Concerns\SumsReportTotals;
use App\Domain\Assets\AssetFilterService;
use App\Http\Requests\Assets\IndexAssetRequest;
use App\Models\Asset;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class IndexAssetsAction
{
    use InteractsWithIndexRequest;
    use SumsReportTotals;

    private const SEARCH_FIELDS = ['name', 'asset_code', 'serial_number', 'barcode'];

    /** Filter request selain branch_id. */
    private const FILTER_KEYS = [
        'asset_category_id',
        'asset_model_id',
        'asset_location_id',
        'department_id',
        'employee_id',
        'supplier_id',
        'status',
        'exclude_status',
        'condition',
    ];

    public function __construct(
        private AssetFilterService $filterService
    ) {}

    /**
     * Total nilai perolehan untuk SELURUH hasil filter (bukan hanya halaman aktif).
     *
     * Batas perusahaan dan cabang sama dengan execute(), termasuk di jalur search.
     *
     * @return array{as_of_date: string, totals: array<string, string>}
     */
    public function summarize(
        IndexAssetRequest $request,
        bool $enforceBranch = false,
        ?int $forcedBranchId = null,
        ?int $companyId = null,
    ): array {
        $query = Asset::query();
        $this->scopeToCompany($query, $companyId);
        $this->applyForcedBranch($query, $enforceBranch, $forcedBranchId);

        if ($request->filled('search')) {
            $this->filterService->applySearch(
                $query,
                $request->string('search')->toString(),
                self::SEARCH_FIELDS,
            );
        } else {
            $this->filterService->applyAdvancedFilters(
                $query,
                $this->extractRequestFilters($request, $this->filterKeys($enforceBranch)),
            );
        }

        return $this->buildReportSummary($query, ['purchase_cost']);
    }

    /**
     * Daftar aset. Dengan $enforceBranch = true, branch_id request diabaikan dan
     * cabang dipaksa ke $forcedBranchId (null = tanpa batasan).
     */
    public function execute(
        IndexAssetRequest $request,
        bool $enforceBranch = false,
        ?int $forcedBranchId = null,
        ?int $companyId = null,
    ): LengthAwarePaginator {
        $query = Asset::query()->with([
            'category',
            'model',
            'branch',
            'location',
            'department',
            'employee',
            'supplier',
            'depreciationExpenseAccount',
            'accumulatedDepreciationAccount',
        ]);

        $this->scopeToCompany($query, $companyId);
        $this->applyForcedBranch($query, $enforceBranch, $forcedBranchId);

        return $this->handleSearchOrPrimaryIndexRequest(
            $request,
            $query,
            $this->filterService,
            self::SEARCH_FIELDS,
            $this->filterKeys($enforceBranch),
            [],
            'created_at',
            [
                'id',
                'asset_code',
                'name',
                'purchase_date',
                'purchase_cost',
                'status',
                'created_at',
                'category',
                'branch',
                'location',
                'department',
                'employee',
                'supplier',
            ],
        );
    }

    /**
     * Cabang paksa diterapkan di luar jalur search maupun filter request. Kolom dikualifikasi karena
     * urutan lewat lokasi/pemasok men-join tabel yang juga punya branch_id.
     *
     * @param  Builder<Asset>  $query
     */
    private function applyForcedBranch(Builder $query, bool $enforceBranch, ?int $forcedBranchId): void
    {
        if ($enforceBranch && $forcedBranchId !== null) {
            $query->where('assets.branch_id', $forcedBranchId);
        }
    }

    /**
     * @return array<int, string>
     */
    private function filterKeys(bool $enforceBranch): array
    {
        return $enforceBranch ? self::FILTER_KEYS : [...self::FILTER_KEYS, 'branch_id'];
    }
}
