<?php

namespace App\Actions\Assets;

use App\Actions\Concerns\InteractsWithIndexRequest;
use App\Actions\Reports\Concerns\SumsReportTotals;
use App\Domain\Assets\AssetFilterService;
use App\Http\Requests\Assets\IndexAssetRequest;
use App\Models\Asset;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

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
     * Laporan memakai branch_id dari request. Controller Aset membatasi cabang dengan
     * $enforceBranch = true dan $forcedBranchId (null = tanpa batasan, view_all_branches).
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

        if ($request->filled('search')) {
            $this->filterService->applySearch(
                $query,
                $request->string('search')->toString(),
                self::SEARCH_FIELDS,
            );
        } else {
            $this->filterService->applyAdvancedFilters(
                $query,
                $this->primaryFilters($request, $enforceBranch, $forcedBranchId),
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
        ]);

        $this->scopeToCompany($query, $companyId);

        // Cabang paksa diterapkan di luar jalur search maupun filter request.
        if ($enforceBranch && $forcedBranchId !== null) {
            $query->where('branch_id', $forcedBranchId);
        }

        $filterKeys = $enforceBranch ? self::FILTER_KEYS : [...self::FILTER_KEYS, 'branch_id'];

        return $this->handleSearchOrPrimaryIndexRequest(
            $request,
            $query,
            $this->filterService,
            self::SEARCH_FIELDS,
            $filterKeys,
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
     * Sama persis dengan jalur daftar agar total selalu cocok.
     *
     * @return array<string, mixed>
     */
    private function primaryFilters(IndexAssetRequest $request, bool $enforceBranch, ?int $forcedBranchId): array
    {
        $filters = [];

        foreach ([...self::FILTER_KEYS, 'branch_id'] as $filterKey) {
            $filters[$filterKey] = $request->get($filterKey);
        }

        if ($enforceBranch) {
            $filters['branch_id'] = $forcedBranchId;
        }

        return $filters;
    }
}
