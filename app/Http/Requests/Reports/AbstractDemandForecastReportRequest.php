<?php

namespace App\Http\Requests\Reports;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\Reports\Concerns\ForcesBranchScopeOnReportRequest;
use App\Models\Warehouse;
use App\Services\Inventory\DemandForecastService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

abstract class AbstractDemandForecastReportRequest extends AbstractReportRequest
{
    use ForcesBranchScopeOnReportRequest {
        prepareForValidation as private applyBranchScope;
    }

    /**
     * Scope cabang + tolak `warehouse_id` asing sebelum validasi (anti-oracle 422 lintas
     * perusahaan/cabang). Gudang tanpa cabang ditolak untuk pengguna yang terikat cabang.
     */
    protected function prepareForValidation(): void
    {
        $this->applyBranchScope();
        $this->assertWarehouseInScope();

        $companyId = app(CompanyScopeResolver::class)->resolve($this, Auth::user());
        app(DemandForecastService::class)->assertReferencesVisibleToCompany($this->all(), $companyId);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function demandForecastRules(): array
    {
        return array_merge(
            $this->searchRules(),
            [
                'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
                'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
                'product_id' => ['nullable', 'integer', 'exists:products,id'],
                'product_category_id' => ['nullable', 'integer', 'exists:product_categories,id'],
                'category_id' => ['nullable', 'integer', 'exists:product_categories,id'],
                'horizon_days' => ['nullable', 'integer', Rule::in(DemandForecastService::HORIZONS)],
                'lookback_days' => ['nullable', 'integer', Rule::in(DemandForecastService::LOOKBACKS)],
                'only_reorder' => ['nullable', 'boolean'],
                'as_of_date' => ['nullable', 'date_format:Y-m-d'],
            ],
            $this->sortByEnumRules([
                'product_name',
                'warehouse_name',
                'category_name',
                'product_category_name',
                'branch_name',
                'available_stock',
                'reorder_point',
                'avg_daily_demand',
                'seasonal_index',
                'forecast_demand',
                'suggested_reorder_qty',
                'confidence',
            ]),
            $this->sortDirectionRules(),
        );
    }

    private function assertWarehouseInScope(): void
    {
        $raw = $this->input('warehouse_id');

        if ($raw === null || $raw === '' || ! is_numeric($raw)) {
            return;
        }

        $warehouseId = (int) $raw;

        if ($warehouseId <= 0) {
            return;
        }

        $warehouse = Warehouse::query()->with('branch:id,company_id')->find($warehouseId);

        if ($warehouse === null) {
            return;
        }

        $companyId = app(CompanyScopeResolver::class)->resolve($this, Auth::user());

        if ($companyId !== null) {
            $warehouseCompanyId = $warehouse->company_id !== null
                ? (int) $warehouse->company_id
                : ($warehouse->branch?->company_id !== null ? (int) $warehouse->branch->company_id : null);
            $warehouseCompanyId ??= app(CompanyScopeResolver::class)->defaultCompanyId();

            if ($warehouseCompanyId !== $companyId) {
                throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
            }
        }

        $effectiveBranch = $this->input('branch_id');

        if ($effectiveBranch === null || $effectiveBranch === '' || ! is_numeric($effectiveBranch)) {
            return;
        }

        $branchId = (int) $effectiveBranch;
        $warehouseBranchId = $warehouse->branch_id !== null ? (int) $warehouse->branch_id : null;

        if ($warehouseBranchId === null || $warehouseBranchId !== $branchId) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }
    }
}
