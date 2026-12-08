<?php

use App\Jobs\DispatchWebhookDeliveryJob;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Tests\Traits\WebhookTestSupport;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('webhooks-api');

beforeEach(function () {
    WebhookTestSupport::fakeDns(['hooks.example.com' => ['93.184.216.34'], 'rebind.example.com' => ['93.184.216.35']]);
    Http::preventStrayRequests();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function whEndpoint(array $attributes = []): WebhookEndpoint
{
    return WebhookEndpoint::factory()->create($attributes);
}

function whOtherCompany(): Company
{
    return Company::factory()->create();
}

/**
 * @return array<string, mixed>
 */
function whPayload(array $overrides = []): array
{
    return [
        'name' => 'ERP Mitra',
        'url' => 'https://hooks.example.com/erp/inbound',
        'events' => ['sales_order.confirmed', 'customer_invoice.paid'],
        ...$overrides,
    ];
}

describe('skema & konfigurasi', function () {
    it('memuat config/webhooks.php sesuai blueprint', function () {
        expect(config('webhooks.queue'))->toBe('default')
            ->and(config('webhooks.allow_insecure_http'))->toBeFalse()
            ->and(config('webhooks.timeout_seconds'))->toBeInt()->toBeBetween(1, 10)
            ->and(config('webhooks.max_attempts'))->toBe(5)
            ->and(config('webhooks.backoff_seconds'))->toBe([60, 300, 900, 3600, 14400])
            ->and(config('webhooks.circuit_breaker_threshold'))->toBe(20)
            ->and(config('webhooks.rotation_grace_hours'))->toBe(24);
    });

    it('membuat tabel dengan unique idempotensi komposit dan menolak duplikat', function () {
        $endpoint = whEndpoint();
        WebhookDelivery::factory()->create(['webhook_endpoint_id' => $endpoint->id, 'idempotency_key' => 'so:1']);

        expect(fn () => WebhookDelivery::factory()->create(['webhook_endpoint_id' => $endpoint->id, 'idempotency_key' => 'so:1']))
            ->toThrow(QueryException::class);

        // Kunci yang sama pada endpoint lain tetap sah.
        WebhookDelivery::factory()->create(['idempotency_key' => 'so:1']);
        expect(WebhookDelivery::query()->where('idempotency_key', 'so:1')->count())->toBe(2);
    });

    it('rollback migrasi 000082 lalu up() memulihkan skema', function () {
        $migration = require database_path('migrations/2026_12_30_000082_create_webhook_tables.php');

        // DDL melakukan implicit commit di MariaDB; try/finally memulihkan skema dan flag migrasi.
        try {
            $migration->down();

            expect(Schema::hasTable('webhook_endpoints'))->toBeFalse()
                ->and(Schema::hasTable('webhook_deliveries'))->toBeFalse();
        } finally {
            $migration->up();
            RefreshDatabaseState::$migrated = false;
        }

        expect(Schema::hasTable('webhook_endpoints'))->toBeTrue()
            ->and(Schema::hasTable('webhook_deliveries'))->toBeTrue()
            ->and(Permission::query()->where('name', 'webhook.create')->exists())->toBeTrue();
    });
});

describe('secret terenkripsi & audit', function () {
    it('menyimpan kedua secret terenkripsi, menyembunyikannya dari serialisasi', function () {
        $endpoint = whEndpoint(['signing_secret' => 'whsec_aktif', 'previous_secret' => 'whsec_lama']);

        $raw = DB::table('webhook_endpoints')->where('id', $endpoint->id)->first();

        expect($raw->signing_secret)->not->toContain('whsec_aktif')
            ->and(Crypt::decryptString($raw->signing_secret))->toBe('whsec_aktif')
            ->and($raw->previous_secret)->not->toContain('whsec_lama')
            ->and($endpoint->refresh()->signing_secret)->toBe('whsec_aktif')
            ->and($endpoint->toArray())->not->toHaveKeys(['signing_secret', 'previous_secret']);
    });

    it('membaca ciphertext rusak sebagai null tanpa exception (safe decrypt)', function () {
        $endpoint = whEndpoint();
        DB::table('webhook_endpoints')->where('id', $endpoint->id)->update(['signing_secret' => 'bukan-ciphertext', 'previous_secret' => 'rusak']);

        $fresh = WebhookEndpoint::query()->findOrFail($endpoint->id);

        expect($fresh->signing_secret)->toBeNull()
            ->and($fresh->previous_secret)->toBeNull()
            ->and($fresh->hasActivePreviousSecret())->toBeFalse();
    });

    it('auditExcludedAttributes meredaksi signing_secret DAN previous_secret dari activity log', function () {
        $endpoint = whEndpoint();
        $endpoint->update([
            'name' => 'Nama Baru',
            'signing_secret' => 'whsec_rahasia_baru',
            'previous_secret' => 'whsec_rahasia_lama',
        ]);

        $payload = Activity::query()->where('subject_type', WebhookEndpoint::class)->get()
            ->map(fn (Activity $a) => json_encode($a->attribute_changes))->implode('|');

        expect($payload)->toContain('Nama Baru')
            ->and($payload)->not->toContain('"signing_secret"')
            ->and($payload)->not->toContain('"previous_secret"')
            ->and($payload)->not->toContain('whsec_rahasia_baru')
            ->and($payload)->not->toContain('whsec_rahasia_lama');
    });
});

describe('CRUD admin', function () {
    it('mengembalikan signing_secret sekali saat create, tidak pernah di show/index', function () {
        WebhookTestSupport::actAsAdmin();

        $created = postJson('/api/webhooks', whPayload())->assertCreated();
        $secret = $created->json('signing_secret');
        $ulid = $created->json('data.ulid');

        expect($secret)->toStartWith('whsec_')
            ->and($created->json('data'))->not->toHaveKeys(['signing_secret', 'previous_secret'])
            ->and(WebhookEndpoint::query()->where('ulid', $ulid)->firstOrFail()->signing_secret)->toBe($secret);

        $show = getJson("/api/webhooks/{$ulid}")->assertOk();
        expect($show->json())->not->toHaveKey('signing_secret')
            ->and(json_encode($show->json()))->not->toContain($secret);

        $index = getJson('/api/webhooks')->assertOk();
        expect(json_encode($index->json()))->not->toContain($secret)
            ->and($index->json('data'))->toHaveCount(1);
    });

    it('create memakai perusahaan aktif & pembuat, dan events dibuat unik', function () {
        $user = WebhookTestSupport::actAsAdmin();

        $ulid = postJson('/api/webhooks', whPayload(['events' => ['sales_order.confirmed']]))
            ->assertCreated()->json('data.ulid');

        $endpoint = WebhookEndpoint::query()->where('ulid', $ulid)->firstOrFail();

        expect($endpoint->company_id)->toBe(WebhookTestSupport::defaultCompany()->id)
            ->and($endpoint->created_by)->toBe($user->id)
            ->and($endpoint->is_active)->toBeTrue()
            ->and($endpoint->events)->toBe(['sales_order.confirmed']);
    });

    it('menolak event wildcard dan event di luar daftar putih dengan 422', function (array $events) {
        WebhookTestSupport::actAsAdmin();

        postJson('/api/webhooks', whPayload(['events' => $events]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('events.0');

        expect(WebhookEndpoint::query()->count())->toBe(0);
    })->with([
        'wildcard penuh' => [['*']],
        'wildcard prefix' => [['sales_order.*']],
        'event tak dikenal' => [['payroll.run_posted']],
        'event huruf besar' => [['Sales_Order.Confirmed']],
    ]);

    it('menolak events kosong, bukan array, dan elemen non-string tanpa HTTP 500', function (mixed $events) {
        WebhookTestSupport::actAsAdmin();

        postJson('/api/webhooks', whPayload(['events' => $events]))->assertUnprocessable();
    })->with([
        'kosong' => [[]],
        'string' => ['sales_order.confirmed'],
        'nested' => [[['sales_order.confirmed']]],
        'angka' => [[1]],
        'duplikat' => [['sales_order.confirmed', 'sales_order.confirmed']],
    ]);

    it('menolak URL yang melanggar guard SSRF dengan 422 + error_code stabil', function (string $url, string $code) {
        WebhookTestSupport::actAsAdmin();

        postJson('/api/webhooks', whPayload(['url' => $url]))
            ->assertUnprocessable()
            ->assertJsonPath('error_code', $code);

        expect(WebhookEndpoint::query()->count())->toBe(0);
    })->with([
        ['http://hooks.example.com/x', 'webhook.url_scheme_not_allowed'],
        ['file:///etc/passwd', 'webhook.url_scheme_not_allowed'],
        ['https://u:p@hooks.example.com/x', 'webhook.url_credentials_not_allowed'],
        ['https://hooks.example.com:8443/x', 'webhook.url_port_not_allowed'],
        ['https://hooks.example.com:3306/x', 'webhook.url_port_not_allowed'],
        ['https://127.0.0.1/x', 'webhook.url_ip_not_allowed'],
        ['https://[::ffff:127.0.0.1]/x', 'webhook.url_ip_not_allowed'],
        ['https://[::ffff:a9fe:a9fe]/x', 'webhook.url_ip_not_allowed'],
        ['https://169.254.169.254/latest/meta-data', 'webhook.url_ip_not_allowed'],
        ['https://tidak-ada.example.com/x', 'webhook.url_host_unresolvable'],
    ]);

    it('menolak host yang ter-resolve ke IP internal saat create', function () {
        WebhookTestSupport::fakeDns(['internal.example.com' => ['10.0.0.8']]);
        WebhookTestSupport::actAsAdmin();

        postJson('/api/webhooks', whPayload(['url' => 'https://internal.example.com/x']))
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'webhook.url_ip_not_allowed');
    });

    it('PUT parsial memvalidasi ulang URL hanya bila dikirim, dan mengubah field lain tanpa URL', function () {
        WebhookTestSupport::actAsAdmin();
        $endpoint = whEndpoint();

        putJson("/api/webhooks/{$endpoint->ulid}", ['name' => 'Nama Baru'])->assertOk()->assertJsonPath('data.name', 'Nama Baru');

        putJson("/api/webhooks/{$endpoint->ulid}", ['url' => 'https://127.0.0.1/x'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'webhook.url_ip_not_allowed');

        putJson("/api/webhooks/{$endpoint->ulid}", ['url' => 'https://hooks.example.com/baru', 'events' => ['webhook.ping']])
            ->assertOk()
            ->assertJsonPath('data.events', ['webhook.ping']);

        expect($endpoint->refresh()->url)->toBe('https://hooks.example.com/baru');
    });

    it('mengaktifkan ulang endpoint menyetel ulang penghitung kegagalan & jejak penonaktifan', function () {
        WebhookTestSupport::actAsAdmin();
        $endpoint = whEndpoint([
            'is_active' => false,
            'consecutive_failures' => 20,
            'disabled_at' => now(),
            'disabled_reason' => 'circuit_breaker_threshold_reached',
        ]);

        putJson("/api/webhooks/{$endpoint->ulid}", ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);

        $endpoint->refresh();
        expect($endpoint->consecutive_failures)->toBe(0)
            ->and($endpoint->disabled_at)->toBeNull()
            ->and($endpoint->disabled_reason)->toBeNull();
    });

    it('menghapus endpoint beserta pengirimannya (cascade)', function () {
        WebhookTestSupport::actAsAdmin();
        $endpoint = whEndpoint();
        WebhookDelivery::factory()->create(['webhook_endpoint_id' => $endpoint->id]);

        deleteJson("/api/webhooks/{$endpoint->ulid}")->assertNoContent();

        expect(WebhookEndpoint::query()->count())->toBe(0)
            ->and(WebhookDelivery::query()->count())->toBe(0);
    });

    it('route memakai ulid dan bukan id numerik di path', function () {
        WebhookTestSupport::actAsAdmin();
        $endpoint = whEndpoint();

        getJson("/api/webhooks/{$endpoint->ulid}")->assertOk()->assertJsonPath('data.ulid', $endpoint->ulid);
        getJson('/api/webhooks/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();
    });
});

describe('izin, perusahaan & cabang', function () {
    it('menolak 403 tanpa izin webhook dan izin granular', function () {
        $endpoint = whEndpoint();
        Sanctum::actingAs(WebhookTestSupport::operator(null, ['webhook']), ['*']);

        getJson('/api/webhooks')->assertOk();
        postJson('/api/webhooks', whPayload())->assertForbidden();
        putJson("/api/webhooks/{$endpoint->ulid}", ['name' => 'x'])->assertForbidden();
        deleteJson("/api/webhooks/{$endpoint->ulid}")->assertForbidden();
        postJson("/api/webhooks/{$endpoint->ulid}/rotate-secret")->assertForbidden();
        postJson("/api/webhooks/{$endpoint->ulid}/test-ping")->assertForbidden();
        postJson("/api/webhooks/{$endpoint->ulid}/deliveries/xx/replay")->assertForbidden();

        Sanctum::actingAs(WebhookTestSupport::operator(null, ['api_key']), ['*']);
        getJson('/api/webhooks')->assertForbidden();
    });

    it('replay terhadap delivery in-flight (pending) ditolak 422 dan tidak mengubah baris', function () {
        Queue::fake();
        WebhookTestSupport::actAsAdmin();
        $endpoint = whEndpoint();
        $delivery = WebhookDelivery::factory()->create(['webhook_endpoint_id' => $endpoint->id, 'status' => 'pending', 'attempts' => 2]);

        postJson("/api/webhooks/{$endpoint->ulid}/deliveries/{$delivery->ulid}/replay")->assertUnprocessable();

        expect($delivery->refresh()->status)->toBe('pending')->and($delivery->attempts)->toBe(2);
        Queue::assertNothingPushed();
    });

    it('endpoint perusahaan lain: 404 seragam untuk semua aksi (tidak ada oracle 422)', function () {
        WebhookTestSupport::actAsAdmin();
        $foreign = whEndpoint(['company_id' => whOtherCompany()->id]);
        $delivery = WebhookDelivery::factory()->create(['webhook_endpoint_id' => $foreign->id, 'status' => 'dead_letter']);

        getJson("/api/webhooks/{$foreign->ulid}")->assertNotFound();
        getJson("/api/webhooks/{$foreign->ulid}/deliveries")->assertNotFound();
        putJson("/api/webhooks/{$foreign->ulid}", ['url' => 'https://127.0.0.1/x', 'events' => ['*']])->assertNotFound();
        deleteJson("/api/webhooks/{$foreign->ulid}")->assertNotFound();
        postJson("/api/webhooks/{$foreign->ulid}/rotate-secret", ['grace_hours' => 'abc'])->assertNotFound();
        postJson("/api/webhooks/{$foreign->ulid}/test-ping")->assertNotFound();
        postJson("/api/webhooks/{$foreign->ulid}/deliveries/{$delivery->ulid}/replay")->assertNotFound();

        expect(getJson('/api/webhooks')->json('data'))->toBeEmpty()
            ->and($foreign->refresh()->name)->not->toBe('x');
    });

    it('operator ber-cabang hanya melihat endpoint cabangnya; endpoint cabang lain 404', function () {
        $branchA = Branch::factory()->create(['company_id' => WebhookTestSupport::defaultCompany()->id]);
        $branchB = Branch::factory()->create(['company_id' => WebhookTestSupport::defaultCompany()->id]);
        Sanctum::actingAs(WebhookTestSupport::operator($branchA->id), ['*']);

        $own = whEndpoint(['branch_id' => $branchA->id]);
        $other = whEndpoint(['branch_id' => $branchB->id]);
        $global = whEndpoint(['branch_id' => null]);

        $ulids = collect(getJson('/api/webhooks')->assertOk()->json('data'))->pluck('ulid')->all();

        expect($ulids)->toBe([$own->ulid]);
        getJson("/api/webhooks/{$other->ulid}")->assertNotFound();
        getJson("/api/webhooks/{$global->ulid}")->assertNotFound();
        putJson("/api/webhooks/{$other->ulid}", ['name' => 'x'])->assertNotFound();
        postJson("/api/webhooks/{$other->ulid}/test-ping")->assertNotFound();

        // Endpoint company-wide (branch_id null) di luar cakupan operator ber-cabang: 404 seragam untuk semua aksi.
        $globalDelivery = WebhookDelivery::factory()->create(['webhook_endpoint_id' => $global->id, 'status' => 'dead_letter']);
        putJson("/api/webhooks/{$global->ulid}", ['name' => 'x'])->assertNotFound();
        deleteJson("/api/webhooks/{$global->ulid}")->assertNotFound();
        postJson("/api/webhooks/{$global->ulid}/rotate-secret")->assertNotFound();
        postJson("/api/webhooks/{$global->ulid}/deliveries/{$globalDelivery->ulid}/replay")->assertNotFound();
        expect($global->refresh()->name)->not->toBe('x')->and($globalDelivery->refresh()->status)->toBe('dead_letter');

        $created = postJson('/api/webhooks', whPayload(['branch_id' => $branchB->id]))->assertCreated();
        expect($created->json('data.branch_id'))->toBe($branchA->id);
    });

    it('menolak branch_id milik perusahaan lain dan input array tanpa HTTP 500', function () {
        WebhookTestSupport::actAsAdmin();
        $foreignBranch = Branch::factory()->create(['company_id' => whOtherCompany()->id]);

        postJson('/api/webhooks', whPayload(['branch_id' => $foreignBranch->id]))->assertUnprocessable()->assertJsonValidationErrors('branch_id');
        postJson('/api/webhooks', whPayload(['branch_id' => [1]]))->assertUnprocessable();
        postJson('/api/webhooks', whPayload(['url' => ['https://a']]))->assertUnprocessable();
        postJson('/api/webhooks', whPayload(['name' => ['x']]))->assertUnprocessable();
    });
});

describe('validasi ketat branch_id & grace_hours', function () {
    it('menolak branch_id non-integer-murni (bool, nol, negatif, notasi ilmiah, float) tanpa HTTP 500', function (mixed $invalid) {
        WebhookTestSupport::actAsAdmin();

        postJson('/api/webhooks', whPayload(['branch_id' => $invalid]))->assertUnprocessable()->assertJsonValidationErrors('branch_id');
    })->with([true, false, 0, -1, '0', '-1', '1e2', 1e2, 1.5, '1.0', [[1]], [['a' => 1]]]);

    it('rotate-secret menolak grace_hours JSON float 1e2 (100.0) sebagai 422 dan tidak merotasi', function () {
        WebhookTestSupport::actAsAdmin();
        $endpoint = whEndpoint(['signing_secret' => 'whsec_tetap']);

        $this->call('POST', "/api/webhooks/{$endpoint->ulid}/rotate-secret", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{"grace_hours":1e2}')
            ->assertUnprocessable();

        expect($endpoint->refresh()->signing_secret)->toBe('whsec_tetap')->and($endpoint->previous_secret)->toBeNull();
    });

    it('operator ber-cabang tidak dapat mengubah branch_id lewat PUT (null maupun cabang lain)', function () {
        $companyId = WebhookTestSupport::defaultCompany()->id;
        $branchA = Branch::factory()->create(['company_id' => $companyId]);
        $branchB = Branch::factory()->create(['company_id' => $companyId]);
        Sanctum::actingAs(WebhookTestSupport::operator($branchA->id), ['*']);
        $own = whEndpoint(['branch_id' => $branchA->id]);

        putJson("/api/webhooks/{$own->ulid}", ['name' => 'Ganti Nama', 'branch_id' => null])->assertOk();
        expect($own->refresh()->branch_id)->toBe($branchA->id)->and($own->name)->toBe('Ganti Nama');

        putJson("/api/webhooks/{$own->ulid}", ['branch_id' => $branchB->id])->assertOk();
        expect($own->refresh()->branch_id)->toBe($branchA->id);
    });
});

describe('rotasi secret & masa tenggang', function () {
    it('memindahkan secret aktif ke previous dengan grace default 24 jam dan mengembalikan secret baru sekali', function () {
        WebhookTestSupport::actAsAdmin();
        $endpoint = whEndpoint(['signing_secret' => 'whsec_lama']);
        Carbon::setTestNow('2026-12-07 10:00:00');

        $response = postJson("/api/webhooks/{$endpoint->ulid}/rotate-secret")->assertOk();

        $endpoint->refresh();
        expect($response->json('signing_secret'))->toStartWith('whsec_')->not->toBe('whsec_lama')
            ->and($endpoint->signing_secret)->toBe($response->json('signing_secret'))
            ->and($endpoint->previous_secret)->toBe('whsec_lama')
            ->and($endpoint->previous_secret_expires_at->toDateTimeString())->toBe('2026-12-08 10:00:00')
            ->and($response->json('data'))->not->toHaveKeys(['signing_secret', 'previous_secret'])
            ->and($response->json('data.rotation_grace_active'))->toBeTrue();

        getJson("/api/webhooks/{$endpoint->ulid}")->assertJsonMissingPath('signing_secret');
    });

    it('menghormati grace_hours kustom, 0 = tanpa masa tenggang, dan menolak nilai tak valid', function () {
        WebhookTestSupport::actAsAdmin();
        $endpoint = whEndpoint(['signing_secret' => 'whsec_a']);
        Carbon::setTestNow('2026-12-07 10:00:00');

        postJson("/api/webhooks/{$endpoint->ulid}/rotate-secret", ['grace_hours' => 72])->assertOk();
        expect($endpoint->refresh()->previous_secret_expires_at->toDateTimeString())->toBe('2026-12-10 10:00:00');

        postJson("/api/webhooks/{$endpoint->ulid}/rotate-secret", ['grace_hours' => 0])->assertOk();
        $endpoint->refresh();
        expect($endpoint->previous_secret)->toBeNull()
            ->and($endpoint->previous_secret_expires_at)->toBeNull();

        foreach (['abc', '1e2', -1, 721, [1], '1.5', true, false, '0x10', '1000'] as $invalid) {
            postJson("/api/webhooks/{$endpoint->ulid}/rotate-secret", ['grace_hours' => $invalid])->assertUnprocessable();
        }
    });

    it('config rotation_grace_hours menjadi default grace', function () {
        WebhookTestSupport::actAsAdmin();
        config(['webhooks.rotation_grace_hours' => 6]);
        $endpoint = whEndpoint();
        Carbon::setTestNow('2026-12-07 10:00:00');

        postJson("/api/webhooks/{$endpoint->ulid}/rotate-secret")->assertOk();

        expect($endpoint->refresh()->previous_secret_expires_at->toDateTimeString())->toBe('2026-12-07 16:00:00');
    });
});

describe('test-ping & replay (tanpa HTTP sinkron)', function () {
    it('test-ping hanya mengantre job (afterCommit, antrean dari config) dan mengembalikan ulid pengiriman', function () {
        config(['webhooks.queue' => 'webhooks-khusus']);
        Queue::fake();
        WebhookTestSupport::actAsAdmin();
        $endpoint = whEndpoint();

        $response = postJson("/api/webhooks/{$endpoint->ulid}/test-ping")->assertStatus(202);

        $delivery = WebhookDelivery::query()->where('ulid', $response->json('data.delivery_ulid'))->firstOrFail();
        expect($delivery->event)->toBe('webhook.ping')
            ->and($delivery->status)->toBe('pending')
            ->and($delivery->attempts)->toBe(0);

        Queue::assertPushed(DispatchWebhookDeliveryJob::class, fn (DispatchWebhookDeliveryJob $job) => $job->deliveryId === $delivery->id
            && $job->queue === 'webhooks-khusus'
            && $job->afterCommit === true);
        Http::assertNothingSent();
    });

    it('test-ping ke endpoint nonaktif ditolak 422', function () {
        Queue::fake();
        WebhookTestSupport::actAsAdmin();
        $endpoint = whEndpoint(['is_active' => false]);

        postJson("/api/webhooks/{$endpoint->ulid}/test-ping")->assertUnprocessable()->assertJsonPath('error_code', 'webhook.endpoint_inactive');
        Queue::assertNothingPushed();
    });

    it('daftar pengiriman terpaginasi, dapat difilter status, dan tidak memuat secret', function () {
        WebhookTestSupport::actAsAdmin();
        $endpoint = whEndpoint();
        WebhookDelivery::factory()->count(2)->create(['webhook_endpoint_id' => $endpoint->id, 'status' => 'delivered']);
        WebhookDelivery::factory()->create(['webhook_endpoint_id' => $endpoint->id, 'status' => 'dead_letter']);
        WebhookDelivery::factory()->create();

        expect(getJson("/api/webhooks/{$endpoint->ulid}/deliveries")->assertOk()->json('data'))->toHaveCount(3)
            ->and(getJson("/api/webhooks/{$endpoint->ulid}/deliveries?status=dead_letter")->json('data'))->toHaveCount(1)
            ->and(getJson("/api/webhooks/{$endpoint->ulid}/deliveries?per_page=2")->json('meta.per_page'))->toBe(2);
    });

    it('replay dead_letter/failed me-reset status & attempts di bawah kunci baris lalu mengantre job', function (string $status) {
        Queue::fake();
        WebhookTestSupport::actAsAdmin();
        $endpoint = whEndpoint();
        $delivery = WebhookDelivery::factory()->create([
            'webhook_endpoint_id' => $endpoint->id,
            'status' => $status,
            'attempts' => 5,
            'http_status' => 500,
            'response_body' => 'boom',
            'error_message' => 'http_500',
            'next_retry_at' => now()->addMinute(),
        ]);

        postJson("/api/webhooks/{$endpoint->ulid}/deliveries/{$delivery->ulid}/replay")
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.attempts', 0);

        $delivery->refresh();
        expect($delivery->status)->toBe('pending')
            ->and($delivery->attempts)->toBe(0)
            ->and($delivery->http_status)->toBeNull()
            ->and($delivery->error_message)->toBeNull()
            ->and($delivery->next_retry_at)->toBeNull();

        Queue::assertPushed(DispatchWebhookDeliveryJob::class, fn (DispatchWebhookDeliveryJob $job) => $job->deliveryId === $delivery->id);
    })->with(['dead_letter', 'failed']);

    it('replay menolak pengiriman delivered/pending, endpoint nonaktif, dan pengiriman milik endpoint lain', function () {
        Queue::fake();
        WebhookTestSupport::actAsAdmin();
        $endpoint = whEndpoint();

        foreach (['delivered', 'pending'] as $status) {
            $delivery = WebhookDelivery::factory()->create(['webhook_endpoint_id' => $endpoint->id, 'status' => $status]);
            postJson("/api/webhooks/{$endpoint->ulid}/deliveries/{$delivery->ulid}/replay")
                ->assertUnprocessable()->assertJsonPath('error_code', 'webhook.delivery_not_replayable');
        }

        $inactive = whEndpoint(['is_active' => false]);
        $dead = WebhookDelivery::factory()->create(['webhook_endpoint_id' => $inactive->id, 'status' => 'dead_letter']);
        postJson("/api/webhooks/{$inactive->ulid}/deliveries/{$dead->ulid}/replay")
            ->assertUnprocessable()->assertJsonPath('error_code', 'webhook.endpoint_inactive');

        $mine = WebhookDelivery::factory()->create(['status' => 'dead_letter']);
        postJson("/api/webhooks/{$endpoint->ulid}/deliveries/{$mine->ulid}/replay")->assertNotFound();
        postJson("/api/webhooks/{$endpoint->ulid}/deliveries/tidak-ada/replay")->assertNotFound();

        Queue::assertNothingPushed();
        expect($dead->refresh()->status)->toBe('dead_letter');
    });
});
