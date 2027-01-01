<?php

use App\Http\Middleware\EnsureExternalPortalContext;
use App\Http\Middleware\EnsurePosTerminalContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;

uses(RefreshDatabase::class)->group('route-permission-scan');

/*
 * Pemindai seluruh route API non-GET.
 * Setiap route yang mengubah data wajib membawa middleware `permission:` (izin aksi),
 * kecuali yang tercantum di $exemptions dengan alasan tertulis.
 */

/**
 * Route yang sengaja tidak memakai middleware `permission:`.
 * Tambahkan entri hanya dengan alasan yang jelas.
 *
 * @return array<string, string> "METHOD uri" => alasan
 */
function nonGetPermissionExemptions(): array
{
    $ownAccount = 'Endpoint milik akun sendiri; hanya memakai sesi login.';
    $approver = 'Alur approver; hak ditentukan penugasan approval, bukan izin modul.';
    $ownUpload = 'Unggah potongan milik akun sendiri; izin fitur ditegakkan saat token dipakai (UploadTokenRule) di endpoint ber-permission.';
    $ownDashboardLayout = 'Layout widget dasbor milik akun sendiri; dibatasi auth()->id() + perusahaan aktif tanpa izin modul.';

    return [
        'POST api/login' => 'Publik sebelum login.',
        'POST api/login/two-factor/verify' => 'Publik; langkah kedua login, diautentikasi tiket sekali pakai dan kode 2FA.',
        'POST api/two-factor' => $ownAccount,
        'DELETE api/two-factor' => $ownAccount,
        'POST api/two-factor/confirm' => $ownAccount,
        'POST api/two-factor/recovery-codes' => $ownAccount,
        'PUT api/two-factor/recovery-codes' => $ownAccount,
        'POST api/logout' => $ownAccount,
        'POST api/forgot-password' => 'Publik; reset password.',
        'POST api/reset-password' => 'Publik; reset password.',
        'PATCH api/profile' => $ownAccount,
        'PUT api/password' => $ownAccount,
        'PUT api/dashboard/layout' => $ownDashboardLayout,
        'DELETE api/dashboard/layout' => $ownDashboardLayout,
        'DELETE api/social/accounts/{socialAccount}' => $ownAccount,
        'POST api/social/exchange' => 'Alur login sosial.',
        'POST api/social/set-password' => $ownAccount,
        'POST api/social/two-factor/verify' => 'Alur login sosial dengan 2FA.',
        'POST api/device-tokens' => $ownAccount,
        'DELETE api/device-tokens/{deviceToken}' => $ownAccount,
        'POST api/notifications/read-all' => $ownAccount,
        'POST api/notifications/{notification}/read' => $ownAccount,
        'POST api/my-approvals/{approvalRequest}/approve' => $approver,
        'POST api/my-approvals/{approvalRequest}/reject' => $approver,
        'POST api/vehicle-loans/{vehicle_loan}/review-assignment' => $approver,
        'POST api/entity-states/{entityType}/{entityId}/transition' => 'Endpoint entity-states; '
            . 'izin dicek middleware entity-state-permission.',
        'POST api/webhooks/payment-gateways/{driver}/{configUlid}' => 'Callback penyedia pembayaran tanpa sesi; '
            . 'diautentikasi kriptografis per konfigurasi (hash_equals) dan dibatasi limiter payment-webhooks.',
        'POST api/webhooks/omnichannel/{channel}' => 'Webhook omnichannel tanpa sesi; '
            . 'diautentikasi kriptografis per kanal oleh adapter (hash_equals) dan dibatasi limiter omnichannel-webhooks.',
        'POST api/webhooks/marketplace/{connection}' => 'Webhook marketplace tanpa sesi; '
            . 'diautentikasi kriptografis per koneksi oleh adapter (hash_equals) dan dibatasi limiter marketplace-webhooks.',
        'POST api/webhooks/snap-bi/{connection}/va-payment' => 'Webhook VA SNAP BI tanpa sesi; '
            . 'diautentikasi kriptografis per koneksi (RSA/HMAC) dan dibatasi limiter snap-bi-webhooks.',
        'POST api/uploads' => $ownUpload,
        'POST api/uploads/{upload}/complete' => $ownUpload,
        'PUT api/uploads/{upload}/chunks/{index}' => $ownUpload,
        'POST api/external/v1/products' => 'API eksternal v1 (Issue #2306): diautentikasi API key terlingkup '
            . 'middleware api.key:products:write (scope API key, bukan sesi/permission pengguna).',
        'PATCH api/external/v1/products/{code}' => 'API eksternal v1 (Issue #2306): diautentikasi API key terlingkup '
            . 'middleware api.key:products:write (scope API key, bukan sesi/permission pengguna).',
        'POST api/external/v1/sales-orders' => 'API eksternal v1 (Issue #2306): diautentikasi API key terlingkup '
            . 'middleware api.key:sales_orders:write (scope API key, bukan sesi/permission pengguna).',
        'POST api/pos/v1/auth/authorize' => 'Handshake PKCE login kasir POS; '
            . 'izin pos.operate dicek di PosPkceAuthController.',
        'POST api/pos/v1/auth/exchange' => 'Penukaran code_verifier PKCE S256 ke token Sanctum pos:operate.',
        'POST api/pos/v1/auth/session' => 'Handshake PKCE publik pra-login terminal POS; '
            . 'dibatasi throttle:pos-auth.',
        'POST api/portal/v1/auth/login' => 'Login portal pelanggan/vendor publik; '
            . 'dibatasi limiter portal-auth dan hak akses ditentukan tipe akun portal.',
        'POST api/biometric/attendance' => 'Ingest mesin absensi biometrik (ADMS/ZKTeco-class push); bukan user. '
            . 'Diautentikasi token perangkat (middleware biometric.device, hash SHA-256, hash_equals) yang terikat '
            . 'perusahaan perangkat, dan dibatasi limiter biometric-ingest. Tidak ada sesi user maupun izin modul.',
        'POST api/mcp' => 'Endpoint MCP HTTP JSON-RPC 2.0 read-only opsional (opt-in MCP_ENABLED); '
            . 'diautentikasi scoped API key (middleware api.key:mcp:read, SHA-256, hash_equals, CIDR, limiter per-key) '
            . 'dan memverifikasi izin RBAC serta cakupan perusahaan/cabang pemilik kunci per pemanggilan tool.',
    ];
}

/**
 * Ambil semua route API non-GET beserta status middleware permission-nya.
 *
 * @return array<string, array{0: string, 1: bool}>
 */
function nonGetApiRoutesWithPermissionFlag(): array
{
    $rows = [];

    /** @var Route $route */
    foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
        $uri = $route->uri();

        if (! str_starts_with($uri, 'api/')) {
            continue;
        }

        foreach ($route->methods() as $method) {
            if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
                continue;
            }

            $hasPermission = collect($route->gatherMiddleware())
                // Middleware Closure (mis. penjaga perusahaan di controller) bukan pemeriksaan izin.
                ->filter(fn (mixed $middleware): bool => is_string($middleware))
                ->contains(fn (string $middleware): bool => (
                    str_starts_with($middleware, 'permission:') && trim(substr($middleware, 11)) !== ''
                ) || (
                    str_starts_with($middleware, 'permission-any:') && trim(substr($middleware, 15)) !== ''
                ) || $middleware === EnsurePosTerminalContext::class
                    || str_starts_with($middleware, EnsurePosTerminalContext::class . ':')
                    || $middleware === EnsureExternalPortalContext::class
                    || str_starts_with($middleware, EnsureExternalPortalContext::class . ':'));

            $key = "{$method} {$uri}";
            $rows[$key] = [$key, $hasPermission];
        }
    }

    ksort($rows);

    return $rows;
}

it('memindai route API non-GET dan menemukan minimal satu route', function () {
    expect(nonGetApiRoutesWithPermissionFlag())->not->toBeEmpty();
});

it('setiap route API non-GET memakai middleware permission atau pengecualian beralasan', function () {
    $exemptions = nonGetPermissionExemptions();

    $violations = collect(nonGetApiRoutesWithPermissionFlag())
        ->filter(fn (array $row) => ! $row[1] && ! array_key_exists($row[0], $exemptions))
        ->keys()
        ->values()
        ->all();

    expect($violations)->toBe([]);
});

it('daftar pengecualian hanya berisi route yang masih ada', function () {
    $existing = array_column(nonGetApiRoutesWithPermissionFlag(), 0);

    foreach (array_keys(nonGetPermissionExemptions()) as $key) {
        expect($existing)->toContain($key);
    }
});
