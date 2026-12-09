<?php

namespace Database\Seeders;

use App\Models\ApiKey;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\ApiKeys\ApiKeyScopes;
use App\Support\ApiKeys\FieldAllowlistFilter;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Data demo API key terlingkup dan webhook keluar (#1163, T4E).
 *
 * - API key: aktif, kedaluwarsa, dan dicabut. Hanya `key_prefix`, `key_hash` (SHA-256) dan `last4` yang disimpan;
 *   plaintext TIDAK PERNAH ditulis ke DB. Hash dibuat dari bahan acak yang langsung dibuang saat baris baru dibuat
 *   (tidak diturunkan dari data tetap), sehingga kunci demo tidak dapat dipakai menembus API; seed ulang tidak
 *   mengganti hash yang sudah ada.
 * - Endpoint webhook: aktif dan nonaktif, URL netral `https://integrasi.perusahaan.contoh/...`. Endpoint aktif hanya
 *   berlangganan `webhook.ping` agar alur bisnis lain (mis. E2E) tidak memicu pengiriman HTTP keluar ke domain demo.
 * - Pengiriman: pending, delivered, failed, dan dead_letter untuk riwayat dan aksi kirim ulang.
 *
 * Idempoten: kunci alami `key_prefix` (API key), (company, name) (endpoint), dan (endpoint, idempotency_key)
 * (pengiriman). Signing secret endpoint hanya dibuat saat baris baru, tidak diganti pada seed ulang.
 * Seluruh waktu relatif terhadap hari ini. Tanpa brand/tenant: perusahaan dan cabang diambil dari data yang ada.
 */
class WebhooksApiDemoSeeder extends Seeder
{
    /**
     * @var list<array{name: string, prefix: string, scopes: list<string>, rate: int, expires: int|null, revoked: int|null, used: int|null}>
     */
    private const API_KEYS = [
        ['name' => 'Integrasi Portal Pelanggan', 'prefix' => 'a1f3c9d2', 'scopes' => [ApiKeyScopes::PRODUCTS_READ, ApiKeyScopes::SALES_ORDERS_READ, ApiKeyScopes::CUSTOMER_INVOICES_READ], 'rate' => 120, 'expires' => 180, 'revoked' => null, 'used' => 1],
        ['name' => 'Sinkronisasi Stok Gudang', 'prefix' => 'b72e48a0', 'scopes' => [ApiKeyScopes::PRODUCTS_READ, ApiKeyScopes::STOCK_READ], 'rate' => 60, 'expires' => null, 'revoked' => null, 'used' => 2],
        ['name' => 'Dasbor Manufaktur dan Proyek', 'prefix' => 'c04d71b9', 'scopes' => [ApiKeyScopes::MANUFACTURING_READ, ApiKeyScopes::PROJECTS_READ, ApiKeyScopes::SUBSCRIPTIONS_READ], 'rate' => 60, 'expires' => 90, 'revoked' => null, 'used' => 5],
        ['name' => 'Integrasi Pemasok Lama', 'prefix' => 'd9e5a316', 'scopes' => [ApiKeyScopes::PRODUCTS_READ], 'rate' => 30, 'expires' => -45, 'revoked' => null, 'used' => 60],
        ['name' => 'Konektor Marketplace Percobaan', 'prefix' => 'e3b80f57', 'scopes' => [ApiKeyScopes::PRODUCTS_READ, ApiKeyScopes::SALES_ORDERS_READ], 'rate' => 60, 'expires' => 120, 'revoked' => 21, 'used' => 25],
    ];

    /**
     * @var list<array{name: string, path: string, events: list<string>, active: bool, failures: int, reason: string|null}>
     */
    private const ENDPOINTS = [
        ['name' => 'Notifikasi Sistem Akuntansi', 'path' => 'akuntansi', 'events' => [WebhookEvents::WEBHOOK_PING], 'active' => true, 'failures' => 0, 'reason' => null],
        ['name' => 'Pemantauan Integrasi Gudang', 'path' => 'gudang', 'events' => [WebhookEvents::WEBHOOK_PING], 'active' => true, 'failures' => 2, 'reason' => null],
        ['name' => 'Penerima Lama Dinonaktifkan', 'path' => 'arsip', 'events' => [WebhookEvents::SALES_ORDER_CONFIRMED, WebhookEvents::CUSTOMER_INVOICE_POSTED], 'active' => false, 'failures' => 20, 'reason' => 'circuit_breaker_threshold_reached'],
    ];

    /**
     * Pengiriman per endpoint: [kunci, event, status, percobaan, http, galat, usia (jam)].
     *
     * @var array<string, list<array{0: string, 1: string, 2: string, 3: int, 4: int|null, 5: string|null, 6: int}>>
     */
    private const DELIVERIES = [
        'akuntansi' => [
            ['demo-wh:akuntansi:1', WebhookEvents::WEBHOOK_PING, WebhookDelivery::STATUS_DELIVERED, 1, 200, null, 30],
            ['demo-wh:akuntansi:2', WebhookEvents::WEBHOOK_PING, WebhookDelivery::STATUS_DELIVERED, 1, 200, null, 6],
            ['demo-wh:akuntansi:3', WebhookEvents::WEBHOOK_PING, WebhookDelivery::STATUS_PENDING, 0, null, null, 0],
        ],
        'gudang' => [
            ['demo-wh:gudang:1', WebhookEvents::WEBHOOK_PING, WebhookDelivery::STATUS_FAILED, 2, 503, 'http_503', 3],
            ['demo-wh:gudang:2', WebhookEvents::WEBHOOK_PING, WebhookDelivery::STATUS_DEAD_LETTER, 5, 500, 'http_500', 48],
        ],
        'arsip' => [
            ['demo-wh:arsip:1', WebhookEvents::SALES_ORDER_CONFIRMED, WebhookDelivery::STATUS_DEAD_LETTER, 5, null, 'connection_error', 72],
        ],
    ];

    public function run(): void
    {
        $companyId = Branch::query()->orderBy('id')->value('company_id')
            ?? Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');

        if ($companyId === null) {
            return;
        }

        $userId = User::query()->where('email', config('app.admin'))->value('id') ?? User::query()->value('id');

        foreach (self::API_KEYS as $row) {
            $this->seedApiKey($row, (int) $companyId, $userId);
        }

        foreach (self::ENDPOINTS as $row) {
            $endpoint = $this->seedEndpoint($row, (int) $companyId, $userId);

            foreach (self::DELIVERIES[$row['path']] as $delivery) {
                $this->seedDelivery($endpoint, $delivery);
            }
        }
    }

    /**
     * @param  array{name: string, prefix: string, scopes: list<string>, rate: int, expires: int|null, revoked: int|null, used: int|null}  $row
     */
    private function seedApiKey(array $row, int $companyId, ?int $userId): void
    {
        $apiKey = ApiKey::query()->firstOrNew(['key_prefix' => ApiKey::KEY_PREFIX_LABEL . $row['prefix']]);

        if (! $apiKey->exists) {
            $apiKey->key_hash = ApiKey::hashKey(bin2hex(random_bytes(32)));
            $apiKey->last4 = substr($apiKey->key_hash, -4);
        }

        $today = Carbon::now();

        $apiKey->fill([
            'company_id' => $companyId,
            'branch_id' => null,
            'name' => $row['name'],
            'scopes' => $row['scopes'],
            'allowed_fields' => FieldAllowlistFilter::normalizeForScopes($row['scopes'], []),
            'allowed_ips' => null,
            'rate_limit_per_minute' => $row['rate'],
            'expires_at' => $row['expires'] === null ? null : $today->copy()->addDays($row['expires']),
            'revoked_at' => $row['revoked'] === null ? null : $today->copy()->subDays($row['revoked']),
            'last_used_at' => $row['used'] === null ? null : $today->copy()->subDays($row['used']),
            'created_by' => $userId,
        ])->save();
    }

    /**
     * @param  array{name: string, path: string, events: list<string>, active: bool, failures: int, reason: string|null}  $row
     */
    private function seedEndpoint(array $row, int $companyId, ?int $userId): WebhookEndpoint
    {
        $endpoint = WebhookEndpoint::query()->firstOrNew(['company_id' => $companyId, 'name' => $row['name']]);

        // Secret hanya dibuat sekali; seed ulang tidak merotasi secret yang sudah ada.
        if (! $endpoint->exists) {
            $endpoint->signing_secret = WebhookEndpoint::generateSecret();
        }

        $endpoint->fill([
            'branch_id' => null,
            'url' => 'https://integrasi.perusahaan.contoh/webhook/' . $row['path'],
            'events' => $row['events'],
            'is_active' => $row['active'],
            'consecutive_failures' => $row['failures'],
            'disabled_at' => $row['active'] ? null : Carbon::now()->subDays(14),
            'disabled_reason' => $row['reason'],
            'last_delivered_at' => $row['active'] && $row['failures'] === 0 ? Carbon::now()->subHours(6) : null,
            'created_by' => $userId,
        ])->save();

        return $endpoint;
    }

    /**
     * @param  array{0: string, 1: string, 2: string, 3: int, 4: int|null, 5: string|null, 6: int}  $row
     */
    private function seedDelivery(WebhookEndpoint $endpoint, array $row): void
    {
        [$key, $event, $status, $attempts, $httpStatus, $error, $ageHours] = $row;
        $createdAt = Carbon::now()->subHours($ageHours);
        $delivered = $status === WebhookDelivery::STATUS_DELIVERED;

        $delivery = WebhookDelivery::query()->updateOrCreate(
            ['webhook_endpoint_id' => $endpoint->id, 'idempotency_key' => $key],
            [
                'company_id' => $endpoint->company_id,
                'event' => $event,
                'payload' => ['event' => $event, 'data' => $this->payloadData($event)],
                'status' => $status,
                'attempts' => $attempts,
                'http_status' => $httpStatus,
                'response_body' => $delivered ? 'ok' : null,
                'error_message' => $error,
                'next_retry_at' => $status === WebhookDelivery::STATUS_FAILED ? Carbon::now()->addMinutes(15) : null,
                'delivered_at' => $delivered ? $createdAt->copy()->addSeconds(2) : null,
            ],
        );

        $delivery->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->saveQuietly();
    }

    /**
     * Isi payload hanya field daftar-putih event (tanpa data pribadi).
     *
     * @return array<string, scalar|null>
     */
    private function payloadData(string $event): array
    {
        return match ($event) {
            WebhookEvents::SALES_ORDER_CONFIRMED => ['order_number' => 'SO-2026-0001', 'status' => 'confirmed', 'currency' => 'IDR'],
            default => ['message' => 'Uji koneksi endpoint webhook'],
        };
    }
}
