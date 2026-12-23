<?php

namespace App\Actions\AssetDashboard;

use App\Models\Asset;
use App\Models\AssetMaintenance;
use App\Support\Company\CompanyQueryScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class GetAssetDashboardDataAction
{
    public function execute(?int $branchId = null, ?int $companyId = null): array
    {
        // Count covers every register row; value totals use the same in-service definition as the
        // book-value report (Asset::IN_SERVICE_STATUSES), so draft/disposed/lost do not inflate them.
        $inService = implode(', ', array_fill(0, count(Asset::IN_SERVICE_STATUSES), '?'));
        $summaryStats = $this->scopeAssets(Asset::query(), $branchId, $companyId)
            ->selectRaw(
                "COUNT(*) as total_assets,
                SUM(CASE WHEN status IN ({$inService}) THEN purchase_cost ELSE 0 END) as total_purchase_cost,
                SUM(CASE WHEN status IN ({$inService}) THEN book_value ELSE 0 END) as total_book_value,
                SUM(CASE WHEN status IN ({$inService}) THEN accumulated_depreciation ELSE 0 END)
                    as total_accumulated_depreciation",
                array_merge(...array_fill(0, 3, Asset::IN_SERVICE_STATUSES)),
            )
            ->first();

        $statusCounts = $this->scopeAssets(Asset::query(), $branchId, $companyId)
            ->select('status', DB::raw('count(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status');

        $statusMapping = [
            'draft' => ['name' => 'Draft', 'color' => '#6B7280'],
            'active' => ['name' => 'Active', 'color' => '#10B981'],
            'maintenance' => ['name' => 'Maintenance', 'color' => '#F59E0B'],
            'disposed' => ['name' => 'Disposed', 'color' => '#EF4444'],
            'lost' => ['name' => 'Lost', 'color' => '#DC2626'],
        ];

        $statusDistribution = [];
        foreach ($statusMapping as $statusCode => $config) {
            $statusDistribution[] = [
                'id' => $statusCode,
                'name' => $config['name'],
                'color' => $config['color'],
                'count' => $statusCounts->get($statusCode, 0),
            ];
        }

        $categoryDistribution = $this->scopeAssets(Asset::query(), $branchId, $companyId)
            ->join('asset_categories', 'assets.asset_category_id', '=', 'asset_categories.id')
            ->select('asset_categories.name', DB::raw('count(*) as count'))
            ->groupBy('asset_categories.id', 'asset_categories.name')
            ->orderByDesc('count')
            ->limit(10)
            ->get();

        $conditionCounts = $this->scopeAssets(Asset::query(), $branchId, $companyId)
            ->select('condition', DB::raw('count(*) as count'))
            ->whereNotNull('condition')
            ->groupBy('condition')
            ->pluck('count', 'condition');

        $conditionMapping = [
            'good' => ['name' => 'Good', 'color' => '#10B981'],
            'needs_repair' => ['name' => 'Needs Repair', 'color' => '#F59E0B'],
            'damaged' => ['name' => 'Damaged', 'color' => '#EF4444'],
        ];

        $conditionOverview = [];
        foreach ($conditionMapping as $conditionCode => $config) {
            $conditionOverview[] = [
                'id' => $conditionCode,
                'name' => $config['name'],
                'color' => $config['color'],
                'count' => $conditionCounts->get($conditionCode, 0),
            ];
        }

        $recentMaintenancesQuery = AssetMaintenance::with(['asset' => function ($query) {
            $query->select('id', 'name', 'asset_code', 'branch_id');
        }])
            ->whereIn('status', ['scheduled', 'in_progress']);

        if ($branchId !== null || $companyId !== null) {
            $recentMaintenancesQuery->whereHas('asset', function (Builder $query) use ($branchId, $companyId): void {
                $this->scopeAssets($query, $branchId, $companyId);
            });
        }

        $recentMaintenances = $recentMaintenancesQuery
            ->orderBy('scheduled_at', 'asc')
            ->limit(5)
            ->get()
            ->map(function ($maintenance) {
                return [
                    'id' => $maintenance->id,
                    'asset_name' => $maintenance->asset->name,
                    'asset_code' => $maintenance->asset->asset_code,
                    'maintenance_type' => $maintenance->maintenance_type,
                    'status' => $maintenance->status,
                    'scheduled_at' => $maintenance->scheduled_at ? $maintenance->scheduled_at->toISOString() : null,
                ];
            });

        $thirtyDaysFromNow = Carbon::now()->addDays(30);
        $warrantyAlerts = $this->scopeAssets(Asset::query(), $branchId, $companyId)
            ->select('id', 'ulid', 'asset_code', 'name', 'warranty_end_date', 'status')
            ->where('status', 'active')
            ->whereNotNull('warranty_end_date')
            ->where('warranty_end_date', '>=', Carbon::now()->toDateString())
            ->where('warranty_end_date', '<=', $thirtyDaysFromNow->toDateString())
            ->orderBy('warranty_end_date', 'asc')
            ->limit(5)
            ->get()
            ->map(function ($asset) {
                return [
                    'id' => $asset->id,
                    'ulid' => $asset->ulid,
                    'asset_code' => $asset->asset_code,
                    'name' => $asset->name,
                    'warranty_end_date' => Carbon::parse($asset->warranty_end_date)->toISOString(),
                    'days_remaining' => (int) Carbon::now()
                        ->startOfDay()
                        ->diffInDays(
                            Carbon::parse($asset->warranty_end_date)
                                ->startOfDay(),
                        ),
                ];
            });

        return [
            'summary' => [
                'total_assets' => $summaryStats->total_assets ?? 0,
                'total_purchase_cost' => (float) ($summaryStats->total_purchase_cost ?? 0),
                'total_book_value' => (float) ($summaryStats->total_book_value ?? 0),
                'total_accumulated_depreciation' => (float) ($summaryStats->total_accumulated_depreciation ?? 0),
            ],
            'status_distribution' => $statusDistribution,
            'category_distribution' => $categoryDistribution,
            'condition_overview' => $conditionOverview,
            'recent_maintenances' => $recentMaintenances,
            'warranty_alerts' => $warrantyAlerts,
        ];
    }

    /**
     * @param  Builder<Asset>  $query
     * @return Builder<Asset>
     */
    private function scopeAssets(Builder $query, ?int $branchId, ?int $companyId): Builder
    {
        if ($branchId !== null) {
            $query->where('assets.branch_id', $branchId);
        }

        CompanyQueryScope::apply($query, $companyId);

        return $query;
    }
}
