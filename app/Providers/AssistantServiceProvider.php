<?php

namespace App\Providers;

use App\Services\Assistant\Tools\ApAgingSummaryTool;
use App\Services\Assistant\Tools\ArAgingSummaryTool;
use App\Services\Assistant\Tools\AssetLookupTool;
use App\Services\Assistant\Tools\AssistantTool;
use App\Services\Assistant\Tools\BusinessHealthSummaryTool;
use App\Services\Assistant\Tools\CashFlowForecastTool;
use App\Services\Assistant\Tools\ConsolidationSummaryTool;
use App\Services\Assistant\Tools\CrmPipelineSummaryTool;
use App\Services\Assistant\Tools\CustomerOutstandingTool;
use App\Services\Assistant\Tools\DraftPurchaseRequestTool;
use App\Services\Assistant\Tools\DraftSalesOrderTool;
use App\Services\Assistant\Tools\DraftSalesQuotationTool;
use App\Services\Assistant\Tools\DraftVehicleLoanTool;
use App\Services\Assistant\Tools\ManufacturingSummaryTool;
use App\Services\Assistant\Tools\MonthEndCloseReadinessTool;
use App\Services\Assistant\Tools\MyPendingApprovalsTool;
use App\Services\Assistant\Tools\MyVehicleLoansTool;
use App\Services\Assistant\Tools\PayrollSummaryTool;
use App\Services\Assistant\Tools\ProjectProfitabilityTool;
use App\Services\Assistant\Tools\PurchaseOrderStatusTool;
use App\Services\Assistant\Tools\ReportLinkTool;
use App\Services\Assistant\Tools\SalesOrderStatusTool;
use App\Services\Assistant\Tools\SearchUserGuideTool;
use App\Services\Assistant\Tools\StockOnHandTool;
use App\Services\Assistant\Tools\SubscriptionMrrSummaryTool;
use App\Services\Assistant\Tools\SupplierOutstandingTool;
use App\Services\Assistant\Tools\TaxComplianceSummaryTool;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Mendaftarkan ToolRegistry (singleton) berisi seluruh tool F1 Asisten AI.
 * Tool di-resolve lewat container agar dependensinya ikut di-inject.
 */
class AssistantServiceProvider extends ServiceProvider
{
    /** @var list<class-string<AssistantTool>> */
    public const F1_TOOLS = [
        ReportLinkTool::class,
        SearchUserGuideTool::class,
        MyPendingApprovalsTool::class,
        MyVehicleLoansTool::class,
        StockOnHandTool::class,
        ArAgingSummaryTool::class,
        ApAgingSummaryTool::class,
        AssetLookupTool::class,
        PurchaseOrderStatusTool::class,
        CustomerOutstandingTool::class,
        SupplierOutstandingTool::class,
        SalesOrderStatusTool::class,
        TaxComplianceSummaryTool::class,
        CrmPipelineSummaryTool::class,
        CashFlowForecastTool::class,
        PayrollSummaryTool::class,
        ProjectProfitabilityTool::class,
        SubscriptionMrrSummaryTool::class,
        ManufacturingSummaryTool::class,
        ConsolidationSummaryTool::class,
        BusinessHealthSummaryTool::class,
        MonthEndCloseReadinessTool::class,
    ];

    /**
     * Tool draft F2 (T2D-PR4, #1010): hanya membaca master dan membentuk prefill; tidak menulis DB.
     *
     * @var list<class-string<AssistantTool>>
     */
    public const F2_DRAFT_TOOLS = [
        DraftVehicleLoanTool::class,
        DraftPurchaseRequestTool::class,
        DraftSalesQuotationTool::class,
        DraftSalesOrderTool::class,
    ];

    public function register(): void
    {
        $this->app->singleton(ToolRegistry::class, function (Application $app): ToolRegistry {
            $registry = new ToolRegistry;

            foreach ([...self::F1_TOOLS, ...self::F2_DRAFT_TOOLS] as $tool) {
                $registry->register($app->make($tool));
            }

            return $registry;
        });
    }
}
