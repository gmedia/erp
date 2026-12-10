<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('payment-gateways');

const PG_CONFIG_PERMISSIONS = [
    'payment_gateway_config',
    'payment_gateway_config.create',
    'payment_gateway_config.edit',
    'payment_gateway_config.delete',
    'payment_intent',
    'payment_intent.create',
];

/**
 * @return array{company: Company, branch: Branch, coa: CoaVersion, accounts: array<string, Account>}
 */
function pgConfigWorld(): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $coa = CoaVersion::factory()->create(['status' => 'active']);

    $accounts = [
        'clearing' => Account::factory()->create(['coa_version_id' => $coa->id, 'code' => '11130', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true]),
        'settlement' => Account::factory()->create(['coa_version_id' => $coa->id, 'code' => '11110', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true]),
        'fee' => Account::factory()->create(['coa_version_id' => $coa->id, 'code' => '52210', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true]),
    ];

    return ['company' => $company, 'branch' => $branch, 'coa' => $coa, 'accounts' => $accounts];
}

/**
 * @param  array{company: Company, branch: Branch, coa: CoaVersion, accounts: array<string, Account>}  $world
 */
function pgConfigUser(array $world, ?int $branchId = null): User
{
    return CreatesBranchScopedUser::make($branchId ?? $world['branch']->id, PG_CONFIG_PERMISSIONS);
}

/**
 * @param  array{company: Company, branch: Branch, coa: CoaVersion, accounts: array<string, Account>}  $world
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pgConfigPayload(array $world, array $overrides = []): array
{
    return [
        'driver' => 'duitku',
        'display_label' => 'Gerbang Pembayaran VA & QRIS Utama',
        'is_active' => false,
        'is_sandbox' => true,
        'fee_bearing_mode' => 'customer',
        'credentials' => ['merchant_code' => 'D9012', 'api_key' => 'kunci-rahasia-uji-123'],
        'webhook_secret' => 'rahasia-webhook-uji-456',
        'supported_channels' => [
            'virtual_account' => ['bca' => ['is_active' => true, 'flat_fee' => '4000', 'percent_fee' => '0']],
            'qris' => ['qris' => ['is_active' => true, 'flat_fee' => '0', 'percent_fee' => '0.7']],
        ],
        'clearing_account_id' => $world['accounts']['clearing']->id,
        'settlement_bank_account_id' => $world['accounts']['settlement']->id,
        'fee_expense_account_id' => $world['accounts']['fee']->id,
        ...$overrides,
    ];
}

/**
 * @param  array{company: Company, branch: Branch, coa: CoaVersion, accounts: array<string, Account>}  $world
 * @param  array<string, mixed>  $overrides
 */
function pgConfigRecord(array $world, array $overrides = []): PaymentGatewayConfig
{
    return PaymentGatewayConfig::query()->create([
        'company_id' => $world['company']->id,
        'driver' => 'xendit',
        'display_label' => 'Gerbang Pembayaran QRIS Alternatif',
        'is_active' => true,
        'is_sandbox' => true,
        'credentials_encrypted' => ['secret_key' => 'xnd-kunci-rahasia-uji'],
        'webhook_secret_encrypted' => 'rahasia-webhook-xendit',
        'supported_channels' => ['qris' => ['QRIS' => true]],
        'fee_bearing_mode' => 'merchant',
        'clearing_account_id' => $world['accounts']['clearing']->id,
        'settlement_bank_account_id' => $world['accounts']['settlement']->id,
        'fee_expense_account_id' => $world['accounts']['fee']->id,
        ...$overrides,
    ]);
}

describe('CRUD konfigurasi via ULID', function () {
    test('membuat konfigurasi dan tidak pernah membocorkan kredensial', function () {
        $world = pgConfigWorld();
        Sanctum::actingAs(pgConfigUser($world), ['*']);

        $response = postJson('/api/payment-gateway-configs', pgConfigPayload($world));

        $response->assertCreated()
            ->assertJsonPath('data.driver', 'duitku')
            ->assertJsonPath('data.has_credentials', true)
            ->assertJsonPath('data.has_webhook_secret', true)
            ->assertJsonPath('data.is_active', false)
            ->assertJsonMissingPath('data.credentials_encrypted')
            ->assertJsonMissingPath('data.webhook_secret_encrypted');

        $body = $response->json('data');
        expect($body['configured_credential_keys'])->toBe(['api_key', 'merchant_code'])
            ->and($body['webhook_url'])->toContain('/api/webhooks/payment-gateways/duitku/' . $body['ulid'])
            ->and($response->getContent())->not->toContain('kunci-rahasia-uji-123')
            ->and($response->getContent())->not->toContain('rahasia-webhook-uji-456');

        $row = DB::table('payment_gateway_configs')->where('ulid', $body['ulid'])->first();
        expect($row->credentials_encrypted)->not->toContain('kunci-rahasia-uji-123')
            ->and($row->webhook_secret_encrypted)->not->toBe('rahasia-webhook-uji-456');
    });

    test('daftar dan detail hanya memuat metadata aman', function () {
        $world = pgConfigWorld();
        Sanctum::actingAs(pgConfigUser($world), ['*']);
        $config = pgConfigRecord($world);

        getJson('/api/payment-gateway-configs')
            ->assertOk()
            ->assertJsonPath('data.0.ulid', $config->ulid)
            ->assertJsonMissingPath('data.0.credentials_encrypted');

        $detail = getJson('/api/payment-gateway-configs/' . $config->ulid)
            ->assertOk()
            ->assertJsonPath('data.ulid', $config->ulid);

        expect($detail->getContent())->not->toContain('xnd-kunci-rahasia-uji')
            ->and($detail->getContent())->not->toContain('rahasia-webhook-xendit');
    });

    test('PUT parsial mempertahankan kredensial dan secret lama, dan clear eksplisit menghapus', function () {
        $world = pgConfigWorld();
        Sanctum::actingAs(pgConfigUser($world), ['*']);
        $config = pgConfigRecord($world);

        putJson('/api/payment-gateway-configs/' . $config->ulid, [
            'display_label' => 'Gerbang Pembayaran QRIS Utama',
            'credentials' => ['secret_key' => ''],
            'webhook_secret' => '',
        ])->assertOk()->assertJsonPath('data.display_label', 'Gerbang Pembayaran QRIS Utama');

        $fresh = $config->refresh();
        expect($fresh->credentials_encrypted)->toBe(['secret_key' => 'xnd-kunci-rahasia-uji'])
            ->and($fresh->webhook_secret_encrypted)->toBe('rahasia-webhook-xendit');

        // Konfigurasi aktif tidak boleh kehilangan kredensial wajib.
        putJson('/api/payment-gateway-configs/' . $config->ulid, [
            'clear_credential_keys' => ['secret_key'],
        ])->assertStatus(422)->assertJsonValidationErrors('is_active');

        putJson('/api/payment-gateway-configs/' . $config->ulid, [
            'is_active' => false,
            'clear_credential_keys' => ['secret_key'],
        ])->assertOk()
            ->assertJsonPath('data.has_credentials', false)
            ->assertJsonPath('data.configured_credential_keys', []);
    });

    test('mengubah driver yang tersimpan ditolak', function () {
        $world = pgConfigWorld();
        Sanctum::actingAs(pgConfigUser($world), ['*']);
        $config = pgConfigRecord($world);

        putJson('/api/payment-gateway-configs/' . $config->ulid, ['driver' => 'duitku'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('driver');
    });
});

describe('Isolasi perusahaan dan validasi akun', function () {
    test('konfigurasi perusahaan lain tidak terlihat dan ditolak 404 seragam', function () {
        $world = pgConfigWorld();
        $foreign = pgConfigWorld();
        $foreignConfig = pgConfigRecord($foreign);
        Sanctum::actingAs(pgConfigUser($world), ['*']);

        getJson('/api/payment-gateway-configs')->assertOk()->assertJsonCount(0, 'data');
        getJson('/api/payment-gateway-configs/' . $foreignConfig->ulid)->assertNotFound();
        putJson('/api/payment-gateway-configs/' . $foreignConfig->ulid, ['display_label' => 'Diubah'])->assertNotFound();
        deleteJson('/api/payment-gateway-configs/' . $foreignConfig->ulid)->assertNotFound();
    });

    test('akun grup non-daun ditolak 422', function () {
        $world = pgConfigWorld();
        $parent = Account::factory()->create([
            'coa_version_id' => $world['coa']->id,
            'code' => '11000',
            'type' => 'asset',
            'normal_balance' => 'debit',
            'is_active' => true,
        ]);
        Account::factory()->create(['parent_id' => $parent->id, 'coa_version_id' => $world['coa']->id]);
        Sanctum::actingAs(pgConfigUser($world), ['*']);

        postJson('/api/payment-gateway-configs', pgConfigPayload($world, ['clearing_account_id' => $parent->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('clearing_account_id');
    });

    test('driver ganda pada satu perusahaan ditolak 422', function () {
        $world = pgConfigWorld();
        pgConfigRecord($world);
        Sanctum::actingAs(pgConfigUser($world), ['*']);

        postJson('/api/payment-gateway-configs', pgConfigPayload($world, ['driver' => 'xendit']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('driver');
    });

    test('konfigurasi tidak dapat diaktifkan tanpa kredensial wajib', function () {
        $world = pgConfigWorld();
        Sanctum::actingAs(pgConfigUser($world), ['*']);

        postJson('/api/payment-gateway-configs', pgConfigPayload($world, [
            'is_active' => true,
            'credentials' => [],
            'webhook_secret' => null,
        ]))->assertStatus(422)->assertJsonValidationErrors('is_active');
    });

    test('hapus ditolak 422 bila sudah punya instruksi pembayaran, dan 204 bila belum', function () {
        $world = pgConfigWorld();
        Sanctum::actingAs(pgConfigUser($world), ['*']);
        $used = pgConfigRecord($world);
        $unused = pgConfigRecord($world, ['driver' => 'duitku', 'credentials_encrypted' => ['api_key' => 'x'], 'supported_channels' => ['qris' => ['qris' => true]]]);

        PaymentIntent::query()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'payment_gateway_config_id' => $used->id,
            'customer_id' => Customer::factory()->create()->id,
            'merchant_reference' => 'PI-' . strtoupper((string) str()->ulid()),
            'idempotency_key' => (string) str()->ulid(),
            'channel_category' => 'qris',
            'channel_code' => 'QRIS',
            'requested_amount' => '100000.00',
            'status' => PaymentIntent::STATUS_CREATED,
            'expires_at' => now()->addDay(),
        ]);

        deleteJson('/api/payment-gateway-configs/' . $used->ulid)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'payment_gateway.config_in_use');

        deleteJson('/api/payment-gateway-configs/' . $unused->ulid)->assertNoContent();
        expect(PaymentGatewayConfig::query()->whereKey($unused->id)->exists())->toBeFalse();
    });
});

describe('Kunci URL publik ULID dan izin', function () {
    test('akses dengan id numerik saat fallback nonaktif ditolak 404', function () {
        $world = pgConfigWorld();
        Sanctum::actingAs(pgConfigUser($world), ['*']);
        $config = pgConfigRecord($world);

        config(['ulid.numeric_route_fallback' => false]);

        getJson('/api/payment-gateway-configs/' . $config->id)->assertNotFound();
        putJson('/api/payment-gateway-configs/' . $config->id, ['display_label' => 'Diubah'])->assertNotFound();
        deleteJson('/api/payment-gateway-configs/' . $config->id)->assertNotFound();
    });

    test('akses dengan ULID acak ditolak 404', function () {
        $world = pgConfigWorld();
        Sanctum::actingAs(pgConfigUser($world), ['*']);
        pgConfigRecord($world);

        getJson('/api/payment-gateway-configs/' . str()->ulid())->assertNotFound();
        putJson('/api/payment-gateway-configs/' . str()->ulid(), ['display_label' => 'Diubah'])->assertNotFound();
        deleteJson('/api/payment-gateway-configs/' . str()->ulid())->assertNotFound();
    });

    test('user tanpa permission konfigurasi ditolak 403', function () {
        $world = pgConfigWorld();
        $config = pgConfigRecord($world);
        Sanctum::actingAs(CreatesBranchScopedUser::make($world['branch']->id, []), ['*']);

        getJson('/api/payment-gateway-configs')->assertForbidden();
        getJson('/api/payment-gateway-configs/' . $config->ulid)->assertForbidden();
        postJson('/api/payment-gateway-configs', pgConfigPayload($world))->assertForbidden();
        putJson('/api/payment-gateway-configs/' . $config->ulid, ['display_label' => 'Diubah'])->assertForbidden();
        deleteJson('/api/payment-gateway-configs/' . $config->ulid)->assertForbidden();
    });
});

describe('Katalog dan kanal aktif', function () {
    test('katalog memuat duitku dan xendit beserta field kredensial', function () {
        $world = pgConfigWorld();
        Sanctum::actingAs(pgConfigUser($world), ['*']);

        $response = getJson('/api/payment-gateway-configs/catalog')->assertOk();
        $drivers = collect($response->json('data'))->keyBy('key');

        expect($drivers->keys()->all())->toContain('duitku', 'xendit')
            ->and(collect($drivers['duitku']['credential_fields'])->pluck('key')->all())->toContain('merchant_code', 'api_key')
            ->and($drivers['xendit']['channels']['qris'])->toContain('QRIS');
    });

    test('kanal aktif hanya dari konfigurasi aktif perusahaan sendiri', function () {
        $world = pgConfigWorld();
        $foreign = pgConfigWorld();
        pgConfigRecord($foreign, ['is_active' => true]);
        $inactive = pgConfigRecord($world, ['is_active' => false]);
        Sanctum::actingAs(pgConfigUser($world), ['*']);

        getJson('/api/payment-gateway-configs/available')->assertOk()->assertJsonCount(0, 'data');

        $inactive->update(['is_active' => true]);

        getJson('/api/payment-gateway-configs/available')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $inactive->ulid)
            ->assertJsonPath('data.0.channels.qris.0.code', 'QRIS')
            ->assertJsonMissingPath('data.0.clearing_account_id');
    });
});
