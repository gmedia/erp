<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\PasswordController;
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
Route::post('login/two-factor/verify', [AuthController::class, 'verifyTwoFactor'])
    ->middleware('throttle:10,1');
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

// === MCP SERVER (opt-in read-only JSON-RPC 2.0, #2295) ===
// Limiter per-key (Valkey) di middleware `api.key` adalah satu-satunya pembatas laju: `throttle:api`
// dikecualikan. Konteks perusahaan diisi dari API key, bukan dari user Sanctum.
Route::withoutMiddleware([ThrottleRequests::class . ':api', ResolveCompanyContext::class])
    ->group(function () {
        require __DIR__ . '/api/mcp.php';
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

// === WEBHOOK SNAP BI VA PAYMENT (publik, T7B2-PR3 #1622) ===
// Tanpa sesi/auth: koneksi ber-ULID menentukan perusahaan; tanda tangan RSA/HMAC diverifikasi per koneksi.
// Dibatasi limiter `snap-bi-webhooks`, bukan `throttle:api`; tanpa ResolveCompanyContext.
Route::prefix('webhooks/snap-bi')
    ->withoutMiddleware([ThrottleRequests::class . ':api', ResolveCompanyContext::class])
    ->middleware('throttle:snap-bi-webhooks')
    ->group(function () {
        require __DIR__ . '/api/snap-bi-webhooks.php';
    });

// === PROTECTED ===
Route::middleware(['auth:sanctum', RejectRestrictedTokenOnGeneralApi::class])->group(function () {
    Route::post('logout', [AuthController::class, 'logout']);
    Route::get('me', [AuthController::class, 'me']);
    Route::patch('profile', [ProfileController::class, 'update']);

    Route::get('social/accounts', [SocialAuthController::class, 'accounts']);
    Route::delete('social/accounts/{socialAccount}', [SocialAuthController::class, 'unlink']);

    // Own account only. The limiter caps guesses at the current password, like the 2FA routes.
    Route::middleware('throttle:10,1')->group(function () {
        Route::put('password', [PasswordController::class, 'update']);
        Route::post('social/set-password', [SocialAuthController::class, 'setPassword']);
    });

    $skip = [
        'mobile-app.php',
        'biometric-ingest.php',
        'pos-v1.php',
        'portal.php',
        'external-v1.php',
        'mcp.php',
        'omnichannel-webhooks.php',
        'marketplace-webhooks.php',
        'snap-bi-webhooks.php',
    ];

    $moduleRouteFiles = glob(__DIR__ . '/api/*.php') ?: [];
    sort($moduleRouteFiles);

    foreach ($moduleRouteFiles as $file) {
        if (in_array(basename($file), $skip, true)) {
            continue;
        }

        require $file;
    }
});
