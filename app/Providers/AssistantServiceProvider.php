<?php

namespace App\Providers;

use App\Services\Assistant\Tools\ApAgingSummaryTool;
use App\Services\Assistant\Tools\ArAgingSummaryTool;
use App\Services\Assistant\Tools\AssetLookupTool;
use App\Services\Assistant\Tools\AssistantTool;
use App\Services\Assistant\Tools\CustomerOutstandingTool;
use App\Services\Assistant\Tools\MyPendingApprovalsTool;
use App\Services\Assistant\Tools\MyVehicleLoansTool;
use App\Services\Assistant\Tools\PurchaseOrderStatusTool;
use App\Services\Assistant\Tools\ReportLinkTool;
use App\Services\Assistant\Tools\SearchUserGuideTool;
use App\Services\Assistant\Tools\StockOnHandTool;
use App\Services\Assistant\Tools\SupplierOutstandingTool;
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
    ];

    public function register(): void
    {
        $this->app->singleton(ToolRegistry::class, function (Application $app): ToolRegistry {
            $registry = new ToolRegistry;

            foreach (self::F1_TOOLS as $tool) {
                $registry->register($app->make($tool));
            }

            return $registry;
        });
    }
}
