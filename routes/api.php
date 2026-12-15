<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\SocialAuthController;
use App\Http\Controllers\PaymentGateway\PaymentGatewayWebhookController;
use App\Http\Middleware\RejectRestrictedTokenOnGeneralApi;
use App\Http\Middleware\ResolveCompanyContext;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

// All routes here are automatically prefixed with /api/ by Laravel
// === AUTH (public) ===
Route::post('login', [AuthController::class, 'login']);
Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
Route::post('reset-password', [AuthController::class, 'resetPassword']);
Route::get('social/policy', [SocialAuthController::class, 'policy']);
Route::get('locale/translations', [AuthController::class, 'translations']);
Route::get('app-config', [AuthController::class, 'appConfig']);
Route::get('social/{provider}/redirect', [SocialAuthController::class, 'redirect'])
    ->middleware('throttle:social-redirect');
Route::get('social/{provider}/callback', [SocialAuthController::class, 'callback'])
    ->middleware('throttle:social-callback');
Route::post('social/exchange', [SocialAuthController::class, 'exchange'])
    ->middleware('throttle:social-exchange');
Route::post('social/two-factor/verify', [SocialAuthController::class, 'verifyTwoFactor'])
    ->middleware('throttle:social-exchange');

require __DIR__ . '/api/mobile-app.php';

// Ingest mesin absensi biometrik (T6D-PR7, #1397): publik, diautentikasi token perangkat (bukan Sanctum user).
require __DIR__ . '/api/biometric-ingest.php';

// === POS NATIVE v1 (PKCE publik + token terminal `pos:operate`, T6C-POS-PR4 #1248) ===
require __DIR__ . '/api/pos-v1.php';

// === EXTERNAL PORTAL v1 (T5B-PR1, #1292) ===
// Login portal publik + endpoint akun portal (`portal:customer|supplier`) dan admin back-office
// internal (`permission:portal_accounts*`). Token portal ditolak di seluruh `/api/*` umum.
require __DIR__ . '/api/portal.php';

// === EXTERNAL v1 (API key terlingkup, T4E-PR1 #1088) ===
// Limiter per-key (Valkey) di middleware `api.key` adalah satu-satunya pembatas laju: `throttle:api`
// dikecualikan. Bukan sanctum: konteks perusahaan diisi dari API key, bukan dari user.
Route::prefix('external/v1')
    ->withoutMiddleware([ThrottleRequests::class . ':api', ResolveCompanyContext::class])
    ->group(function () {
        require __DIR__ . '/api/external-v1.php';
    });

// === WEBHOOK PAYMENT GATEWAY (publik, T5B-PG-PR5 #1210) ===
// Tanpa sesi/auth: `company_id` hanya diturunkan dari PaymentGatewayConfig ber-ULID. Dibatasi limiter
// `payment-webhooks` (120/menit per IP + ULID), bukan `throttle:api`; tanpa ResolveCompanyContext.
Route::post('webhooks/payment-gateways/{driver}/{configUlid}', PaymentGatewayWebhookController::class)
    ->withoutMiddleware([ThrottleRequests::class . ':api', ResolveCompanyContext::class])
    ->middleware('throttle:payment-webhooks');

// === WEBHOOK OMNICHANNEL (publik, T6C-CRM-PR3 #1454) ===
// Tanpa sesi/auth: kanal ber-ULID menentukan perusahaan; verifikasi per kanal oleh adapter.
// Dibatasi limiter `omnichannel-webhooks`, bukan `throttle:api`; tanpa ResolveCompanyContext.
Route::prefix('webhooks/omnichannel')
    ->withoutMiddleware([ThrottleRequests::class . ':api', ResolveCompanyContext::class])
    ->middleware('throttle:omnichannel-webhooks')
    ->group(function () {
        require __DIR__ . '/api/omnichannel-webhooks.php';
    });

// === WEBHOOK MARKETPLACE (publik, T6C-MKT-PR2 #1461) ===
// Tanpa sesi/auth: koneksi ber-ULID menentukan perusahaan; verifikasi per koneksi oleh adapter.
// Dibatasi limiter `marketplace-webhooks`, bukan `throttle:api`; tanpa ResolveCompanyContext.
Route::prefix('webhooks/marketplace')
    ->withoutMiddleware([ThrottleRequests::class . ':api', ResolveCompanyContext::class])
    ->middleware('throttle:marketplace-webhooks')
    ->group(function () {
        require __DIR__ . '/api/marketplace-webhooks.php';
    });

// === PROTECTED ===
Route::middleware(['auth:sanctum', RejectRestrictedTokenOnGeneralApi::class])->group(function () {
    Route::post('logout', [AuthController::class, 'logout']);
    Route::get('me', [AuthController::class, 'me']);
    Route::patch('profile', [ProfileController::class, 'update']);

    Route::get('social/accounts', [SocialAuthController::class, 'accounts']);
    Route::delete('social/accounts/{socialAccount}', [SocialAuthController::class, 'unlink']);
    Route::post('social/set-password', [SocialAuthController::class, 'setPassword']);

    require __DIR__ . '/api/ap-disbursement-batches.php';
    require __DIR__ . '/api/ap-payments.php';
    require __DIR__ . '/api/account-mappings.php';
    require __DIR__ . '/api/accounts.php';
    require __DIR__ . '/api/admin-settings.php';
    require __DIR__ . '/api/aging-dashboard.php';
    require __DIR__ . '/api/api-keys.php';
    require __DIR__ . '/api/approval-audit-trail.php';
    require __DIR__ . '/api/approval-delegations.php';
    require __DIR__ . '/api/approval-flows.php';
    require __DIR__ . '/api/approval-monitoring.php';
    require __DIR__ . '/api/security-logs.php';
    require __DIR__ . '/api/audit-logs.php';
    require __DIR__ . '/api/asset-categories.php';
    require __DIR__ . '/api/asset-depreciation-runs.php';
    require __DIR__ . '/api/asset-locations.php';
    require __DIR__ . '/api/asset-maintenances.php';
    require __DIR__ . '/api/asset-models.php';
    require __DIR__ . '/api/asset-movements.php';
    require __DIR__ . '/api/asset-stocktakes.php';
    require __DIR__ . '/api/assets.php';
    require __DIR__ . '/api/assistant.php';
    require __DIR__ . '/api/bank-reconciliations.php';
    require __DIR__ . '/api/branches.php';
    require __DIR__ . '/api/hr-leaves.php';
    require __DIR__ . '/api/budgets.php';
    require __DIR__ . '/api/coa-versions.php';
    require __DIR__ . '/api/companies.php';
    require __DIR__ . '/api/intercompany.php';
    require __DIR__ . '/api/consolidation.php';
    require __DIR__ . '/api/customer-categories.php';
    require __DIR__ . '/api/customers.php';
    require __DIR__ . '/api/customer-invoices.php';
    require __DIR__ . '/api/crm-leads.php';
    require __DIR__ . '/api/crm-activities.php';
    require __DIR__ . '/api/crm-opportunities.php';
    require __DIR__ . '/api/omnichannel.php';
    require __DIR__ . '/api/field-sales.php';
    require __DIR__ . '/api/marketplace.php';
    require __DIR__ . '/api/ar-receipts.php';
    require __DIR__ . '/api/credit-notes.php';
    require __DIR__ . '/api/currencies.php';
    require __DIR__ . '/api/dashboard.php';
    require __DIR__ . '/api/document-sequences.php';
    require __DIR__ . '/api/financial-dashboard.php';
    require __DIR__ . '/api/departments.php';
    require __DIR__ . '/api/device-tokens.php';
    require __DIR__ . '/api/employees.php';
    require __DIR__ . '/api/cash-flow-forecast.php';
    require __DIR__ . '/api/hr-profiles.php';
    require __DIR__ . '/api/recruitment.php';
    require __DIR__ . '/api/biometric.php';
    require __DIR__ . '/api/custom-fields.php';
    require __DIR__ . '/api/exchange-rates.php';
    require __DIR__ . '/api/fiscal-years.php';
    require __DIR__ . '/api/fx-revaluations.php';
    require __DIR__ . '/api/goods-receipts.php';
    require __DIR__ . '/api/hr-payroll-runs.php';
    require __DIR__ . '/api/hr-attendance.php';
    require __DIR__ . '/api/hr-overtime.php';
    require __DIR__ . '/api/shift-scheduling.php';
    require __DIR__ . '/api/pivot-bi.php';
    require __DIR__ . '/api/performance.php';
    require __DIR__ . '/api/inventory-stocktakes.php';
    require __DIR__ . '/api/journal-entries.php';
    require __DIR__ . '/api/general-ledger-report.php';
    require __DIR__ . '/api/landed-costs.php';
    require __DIR__ . '/api/my-approvals.php';
    require __DIR__ . '/api/period-closings.php';
    require __DIR__ . '/api/permissions.php';
    require __DIR__ . '/api/pipeline-audit-trail.php';
    require __DIR__ . '/api/pipeline-dashboard.php';
    require __DIR__ . '/api/pipelines.php';
    require __DIR__ . '/api/positions.php';
    require __DIR__ . '/api/posting-journals.php';
    require __DIR__ . '/api/pos-backoffice.php';
    require __DIR__ . '/api/product-categories.php';
    require __DIR__ . '/api/product-lots.php';
    require __DIR__ . '/api/product-prices.php';
    require __DIR__ . '/api/product-serials.php';
    require __DIR__ . '/api/products.php';
    require __DIR__ . '/api/projects.php';
    require __DIR__ . '/api/recurring-journals.php';
    require __DIR__ . '/api/sales-quotations.php';
    require __DIR__ . '/api/sales-orders.php';
    require __DIR__ . '/api/delivery-orders.php';
    require __DIR__ . '/api/sales-returns.php';
    require __DIR__ . '/api/purchase-orders.php';
    require __DIR__ . '/api/purchase-requests.php';
    require __DIR__ . '/api/report-configurations.php';
    require __DIR__ . '/api/reports.php';
    require __DIR__ . '/api/stock-adjustments.php';
    require __DIR__ . '/api/stock-monitor.php';
    require __DIR__ . '/api/stock-movements.php';
    require __DIR__ . '/api/stock-transfers.php';
    require __DIR__ . '/api/supplier-bills.php';
    require __DIR__ . '/api/trial-balance-report.php';
    require __DIR__ . '/api/uploads.php';
    require __DIR__ . '/api/user-guide.php';
    require __DIR__ . '/api/warehouse-reorder-points.php';
    require __DIR__ . '/api/webhooks.php';
    require __DIR__ . '/api/payment-gateways.php';
    require __DIR__ . '/api/pos-backoffice.php';
    require __DIR__ . '/api/business-health-checks.php';
    require __DIR__ . '/api/payroll-rules.php';
    require __DIR__ . '/api/supplier-categories.php';
    require __DIR__ . '/api/supplier-returns.php';
    require __DIR__ . '/api/suppliers.php';
    require __DIR__ . '/api/system-health.php';
    require __DIR__ . '/api/tax-master.php';
    require __DIR__ . '/api/tax-invoices.php';
    require __DIR__ . '/api/coretax-exports.php';
    require __DIR__ . '/api/subscriptions.php';
    require __DIR__ . '/api/units.php';
    require __DIR__ . '/api/users.php';
    require __DIR__ . '/api/notifications.php';
    require __DIR__ . '/api/vehicle-drivers.php';
    require __DIR__ . '/api/vehicle-units.php';
    require __DIR__ . '/api/vehicle-loans.php';
    require __DIR__ . '/api/expense-categories.php';
    require __DIR__ . '/api/petty-cash.php';
    require __DIR__ . '/api/treasury-expenses.php';
    require __DIR__ . '/api/manufacturing.php';
    require __DIR__ . '/api/subcontracting.php';
    require __DIR__ . '/api/manufacturing-routing.php';
    require __DIR__ . '/api/manufacturing-cost-variance.php';
    require __DIR__ . '/api/manufacturing-crp.php';
    require __DIR__ . '/api/qc-inspections.php';
    require __DIR__ . '/api/warehouses.php';
    require __DIR__ . '/api/warehouse-locations.php';
    require __DIR__ . '/api/warehouse-putaway-rules.php';
    require __DIR__ . '/api/warehouse-pick-waves.php';
    require __DIR__ . '/api/wms-barcode.php';
});
