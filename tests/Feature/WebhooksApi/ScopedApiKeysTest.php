<?php

use App\Console\Commands\PruneApiKeyUsageLogsCommand;
use App\Http\Controllers\ExternalV1\ExternalApiController;
use App\Http\Middleware\AuthenticateScopedApiKey;
use App\Models\ApiKey;
use App\Models\ApiKeyUsageLog;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CustomerInvoice;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Spatie\Activitylog\Models\Activity;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\artisan;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('webhooks-api');

const API_KEY_ADMIN_PERMISSIONS = [
    'api_key', 'api_key.create', 'api_key.edit', 'api_key.delete', 'api_key.rotate', 'api_key.revoke',
];

function defaultCompany(): Company
{
    return Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
}

/**
 * Operator dengan employment di perusahaan default (EmploymentFactory membuat perusahaan baru
 * per baris, sehingga perusahaan aktif harus dipaksa eksplisit).
 *
 * @param  list<string>  $permissions
 */
function apiKeyOperator(?int $branchId = null, array $permissions = API_KEY_ADMIN_PERMISSIONS): User
{
    $user = CreatesBranchScopedUser::make($branchId, $permissions);
    Employment::query()->where('employee_id', $user->employee->id)->update(['company_id' => defaultCompany()->id]);

    return $user->refresh();
}

function apiKeyAdmin(?int $branchId = null): void
{
    Sanctum::actingAs(apiKeyOperator($branchId), ['*']);
}

/**
 * @param  array<string, mixed>  $attributes
 * @return array{0: ApiKey, 1: string}
 */
function makeKey(array $attributes = []): array
{
    return ApiKey::factory()->createWithPlain($attributes);
}

/**
 * @return array<string, string>
 */
function bearer(string $plain): array
{
    return ['Authorization' => 'Bearer ' . $plain];
}

/**
 * @return array{company: Company, branch: Branch, warehouse: Warehouse}
 */
function tenant(): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id, 'company_id' => $company->id]);

    return ['company' => $company, 'branch' => $branch, 'warehouse' => $warehouse];
}

describe('Skema, izin, dan model', function () {
    it('membuat tabel api_keys dan api_key_usage_logs beserta kolom kunci', function () {
        expect(Schema::hasColumns('api_keys', [
            'ulid', 'company_id', 'branch_id', 'name', 'key_prefix', 'key_hash', 'last4', 'scopes',
            'allowed_fields', 'allowed_ips', 'rate_limit_per_minute', 'expires_at', 'revoked_at',
            'last_used_at', 'created_by',
        ]))->toBeTrue()
            ->and(Schema::hasColumns('api_key_usage_logs', [
                'api_key_id', 'company_id', 'method', 'path', 'status_code', 'ip_address', 'user_agent',
                'duration_ms', 'created_at',
            ]))->toBeTrue()
            ->and(Schema::hasIndex('api_keys', ['company_id', 'revoked_at']))->toBeTrue()
            ->and(Schema::hasIndex('api_key_usage_logs', ['api_key_id', 'created_at']))->toBeTrue()
            ->and(Schema::hasIndex('api_keys', ['key_hash'], 'unique'))->toBeTrue()
            ->and(Schema::hasIndex('api_keys', ['key_prefix'], 'unique'))->toBeTrue();
    });

    it('mendaftarkan izin api_key dan webhook dengan parent', function () {
        foreach (['api_key.create', 'api_key.rotate', 'api_key.revoke', 'webhook.replay', 'webhook.test'] as $name) {
            $permission = Permission::query()->where('name', $name)->first();

            expect($permission)->not->toBeNull()
                ->and($permission->parent?->name)->toBe(explode('.', $name)[0]);
        }
    });

    it('menghasilkan kunci berformat erp_live_<8hex>_<64hex> dengan hash SHA-256 dan last4', function () {
        $credentials = ApiKey::generateCredentials();

        expect($credentials['plain'])->toMatch(ApiKey::KEY_PATTERN)
            ->and($credentials['key_prefix'])->toBe(substr($credentials['plain'], 0, 17))
            ->and($credentials['key_hash'])->toBe(hash('sha256', $credentials['plain']))
            ->and($credentials['last4'])->toBe(substr($credentials['plain'], -4));
    });

    it('menyembunyikan key_hash dari serialisasi dan tidak mencatatnya di activity log', function () {
        apiKeyAdmin();

        $response = postJson('/api/api-keys', ['name' => 'ERP Mitra', 'scopes' => ['products:read']])->assertCreated();
        $apiKey = ApiKey::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();

        expect($apiKey->toArray())->not->toHaveKey('key_hash');

        $apiKey->update(['key_hash' => hash('sha256', 'lain'), 'name' => 'ERP Mitra 2']);

        $payload = Activity::query()->where('subject_type', ApiKey::class)->get()
            ->map(fn (Activity $a) => json_encode($a->attribute_changes))->implode('|');

        expect($payload)->not->toContain('key_hash')
            ->and($payload)->not->toContain($apiKey->key_hash)
            ->and($payload)->toContain('ERP Mitra 2');
    });

    it('rollback migrasi 000081 dan 000080 lalu up() memulihkan skema', function () {
        $tables = require database_path('migrations/2026_12_30_000081_create_api_keys_tables.php');
        $permissions = require database_path('migrations/2026_12_30_000080_add_webhooks_api_permissions.php');

        // DDL melakukan implicit commit di MariaDB; try/finally memulihkan skema dan flag migrasi.
        try {
            $tables->down();
            $permissions->down();

            expect(Schema::hasTable('api_keys'))->toBeFalse()
                ->and(Schema::hasTable('api_key_usage_logs'))->toBeFalse()
                ->and(Permission::query()->where('name', 'like', 'api_key%')->exists())->toBeFalse()
                ->and(Permission::query()->where('name', 'like', 'webhook%')->exists())->toBeFalse();
        } finally {
            $tables->up();
            $permissions->up();
            RefreshDatabaseState::$migrated = false;
        }

        expect(Schema::hasTable('api_keys'))->toBeTrue()
            ->and(Permission::query()->where('name', 'api_key.create')->exists())->toBeTrue();
    });
});

describe('Admin CRUD, one-time reveal, rotate, revoke', function () {
    it('mengembalikan plaintext sekali saat create, tidak pernah di show/index, dan tidak menyimpannya', function () {
        apiKeyAdmin();

        $created = postJson('/api/api-keys', [
            'name' => 'Portal Pelanggan',
            'scopes' => ['products:read', 'stock:read'],
        ])->assertCreated();

        $plain = $created->json('plain_text_key');
        $ulid = $created->json('data.ulid');

        expect($plain)->toMatch(ApiKey::KEY_PATTERN)
            ->and($created->json('data'))->not->toHaveKey('key_hash');

        $stored = ApiKey::query()->where('ulid', $ulid)->firstOrFail();
        expect($stored->key_hash)->toBe(hash('sha256', $plain))
            ->and($stored->key_prefix)->toBe(substr($plain, 0, 17))
            ->and($stored->last4)->toBe(substr($plain, -4))
            ->and(json_encode($stored->getAttributes()))->not->toContain($plain);

        foreach (["/api/api-keys/{$ulid}", '/api/api-keys'] as $url) {
            $body = getJson($url)->assertOk()->getContent();
            expect($body)->not->toContain($plain)
                ->and($body)->not->toContain('key_hash')
                ->and($body)->not->toContain('plain_text_key')
                ->and($body)->not->toContain($stored->key_hash);
        }
    });

    it('menyimpan allowed_fields eksplisit: baseline aman bila kosong, subset + identitas bila diminta', function () {
        apiKeyAdmin();

        $baseline = postJson('/api/api-keys', ['name' => 'Baseline', 'scopes' => ['products:read']])->assertCreated();
        expect($baseline->json('data.allowed_fields.products'))->toBe([
            'code', 'name', 'type', 'category_name', 'unit_name', 'selling_price', 'cost', 'is_active', 'updated_at',
        ])->and($baseline->json('data.allowed_fields'))->not->toHaveKey('sales_orders');

        $subset = postJson('/api/api-keys', [
            'name' => 'Subset',
            'scopes' => ['stock:read'],
            'allowed_fields' => ['stock' => ['balance_after']],
        ])->assertCreated();
        expect($subset->json('data.allowed_fields.stock'))->toBe(['product_code', 'warehouse_code', 'balance_after']);
    });

    it('menolak scope wildcard, scope tak dikenal, field PII, dan resource tanpa scope dengan 422', function () {
        apiKeyAdmin();

        postJson('/api/api-keys', ['name' => 'X', 'scopes' => ['*']])->assertStatus(422)->assertJsonValidationErrors(['scopes.0']);
        postJson('/api/api-keys', ['name' => 'X', 'scopes' => ['products:*']])->assertStatus(422);
        postJson('/api/api-keys', ['name' => 'X', 'scopes' => ['users:read']])->assertStatus(422);

        foreach (['email', 'phone', 'npwp', 'nik', 'salary'] as $pii) {
            postJson('/api/api-keys', [
                'name' => 'X',
                'scopes' => ['products:read'],
                'allowed_fields' => ['products' => ['code', $pii]],
            ])->assertStatus(422)->assertJsonValidationErrors(['allowed_fields']);
        }

        postJson('/api/api-keys', [
            'name' => 'X',
            'scopes' => ['products:read'],
            'allowed_fields' => ['sales_orders' => ['ulid']],
        ])->assertStatus(422)->assertJsonValidationErrors(['allowed_fields']);

        expect(ApiKey::query()->count())->toBe(0);
    });

    it('memvalidasi CIDR, kedaluwarsa, cabang, dan input array tanpa HTTP 500', function () {
        apiKeyAdmin();

        postJson('/api/api-keys', ['name' => 'X', 'scopes' => ['products:read'], 'allowed_ips' => ['10.0.0.0/33']])->assertStatus(422);
        postJson('/api/api-keys', ['name' => 'X', 'scopes' => ['products:read'], 'allowed_ips' => ['bukan-ip']])->assertStatus(422);
        postJson('/api/api-keys', ['name' => 'X', 'scopes' => ['products:read'], 'allowed_ips' => [['x']]])->assertStatus(422);
        postJson('/api/api-keys', ['name' => 'X', 'scopes' => ['products:read'], 'expires_at' => now()->subDay()->toDateTimeString()])
            ->assertStatus(422)->assertJsonValidationErrors(['expires_at']);
        postJson('/api/api-keys', ['name' => 'X', 'scopes' => ['products:read'], 'branch_id' => [1]])->assertStatus(422);
        postJson('/api/api-keys', ['name' => ['a'], 'scopes' => 'products:read'])->assertStatus(422);

        $foreign = tenant();
        postJson('/api/api-keys', ['name' => 'X', 'scopes' => ['products:read'], 'branch_id' => $foreign['branch']->id])
            ->assertStatus(422)->assertJsonValidationErrors(['branch_id']);

        postJson('/api/api-keys', [
            'name' => 'Valid',
            'scopes' => ['products:read'],
            'allowed_ips' => ['203.0.113.0/24', '2001:db8::/32', '198.51.100.7'],
            'expires_at' => now()->addMonth()->toDateTimeString(),
        ])->assertCreated();
    });

    it('menolak allowed_fields.<resource> non-array (string/int/bool) dengan 422 tanpa melebarkan baseline', function () {
        apiKeyAdmin();

        foreach (['code', 123, true, false, 1.5] as $invalid) {
            postJson('/api/api-keys', [
                'name' => 'X',
                'scopes' => ['products:read'],
                'allowed_fields' => ['products' => $invalid],
            ])->assertStatus(422)->assertJsonValidationErrors(['allowed_fields.products']);
        }

        [$apiKey] = makeKey(['scopes' => ['products:read'], 'allowed_fields' => ['products' => ['code']]]);
        putJson("/api/api-keys/{$apiKey->ulid}", ['allowed_fields' => ['products' => 'code']])->assertStatus(422);
        putJson("/api/api-keys/{$apiKey->ulid}", ['allowed_fields' => ['products' => true]])->assertStatus(422);

        expect($apiKey->refresh()->allowed_fields)->toBe(['products' => ['code']])
            ->and(ApiKey::query()->count())->toBe(1);

        // null / [] tetap berarti baseline aman (bukan pelebaran ke seluruh kolom).
        $baseline = postJson('/api/api-keys', ['name' => 'Baseline', 'scopes' => ['products:read'], 'allowed_fields' => ['products' => []]])->assertCreated();
        expect($baseline->json('data.allowed_fields.products'))->not->toContain('email');
    });

    it('menolak rate_limit_per_minute dan branch_id bukan integer positif murni dengan 422', function () {
        apiKeyAdmin();

        foreach ([true, false, '1e2', '100.0', 0, -1, '0', '-1', [60], 'abc'] as $invalid) {
            postJson('/api/api-keys', ['name' => 'X', 'scopes' => ['products:read'], 'rate_limit_per_minute' => $invalid])
                ->assertStatus(422)->assertJsonValidationErrors(['rate_limit_per_minute']);
        }

        foreach ([true, '1e2', 0, -1, '0'] as $invalid) {
            postJson('/api/api-keys', ['name' => 'X', 'scopes' => ['products:read'], 'branch_id' => $invalid])
                ->assertStatus(422)->assertJsonValidationErrors(['branch_id']);
        }

        // PHP meng-encode 100.0 sebagai `100`; kirim JSON mentah agar float/notasi ilmiah benar-benar sampai ke server.
        foreach (['rate_limit_per_minute' => ['1e2', '100.0', '1.5e1'], 'branch_id' => ['1.0', '1e0']] as $field => $literals) {
            foreach ($literals as $literal) {
                $this->call('POST', '/api/api-keys', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
                    '{"name":"X","scopes":["products:read"],"' . $field . '":' . $literal . '}')
                    ->assertStatus(422)->assertJsonValidationErrors([$field]);
            }
        }

        postJson('/api/api-keys', ['name' => 'Valid', 'scopes' => ['products:read'], 'rate_limit_per_minute' => 120])
            ->assertCreated()->assertJsonPath('data.rate_limit_per_minute', 120);
        postJson('/api/api-keys', ['name' => 'Valid2', 'scopes' => ['products:read'], 'rate_limit_per_minute' => '90'])
            ->assertCreated()->assertJsonPath('data.rate_limit_per_minute', 90);

        expect(ApiKey::query()->count())->toBe(2);
    });

    it('cabang yang masih dipakai API key tidak dapat dihapus dan branch_id tidak pernah melebar menjadi null', function () {
        $branch = Branch::factory()->create(['company_id' => defaultCompany()->id]);
        [$apiKey] = makeKey(['branch_id' => $branch->id]);

        expect(fn () => DB::table('branches')->where('id', $branch->id)->delete())->toThrow(QueryException::class);

        $apiKey->refresh();
        expect($apiKey->branch_id)->toBe($branch->id)
            ->and(Branch::query()->whereKey($branch->id)->exists())->toBeTrue();

        // Setelah key dihapus, cabang baru boleh dihapus.
        $apiKey->delete();
        DB::table('branches')->where('id', $branch->id)->delete();
        expect(Branch::query()->whereKey($branch->id)->exists())->toBeFalse();
    });

    it('menolak 403 company.scope_forbidden bila operator ber-cakupan cabang Company A membuat key di Company B', function () {
        $companyA = defaultCompany();
        $branchA1 = Branch::factory()->create(['company_id' => $companyA->id]);
        $foreign = tenant();

        $operator = CreatesBranchScopedUser::make($branchA1->id, API_KEY_ADMIN_PERMISSIONS, ['view_all_companies']);
        Sanctum::actingAs($operator->refresh(), ['*']);

        $headers = ['X-Company-Id' => (string) $foreign['company']->id];

        postJson('/api/api-keys', ['name' => 'Lintas', 'scopes' => ['products:read']], $headers)
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        postJson('/api/api-keys', ['name' => 'Lintas', 'scopes' => ['products:read'], 'branch_id' => $foreign['branch']->id], $headers)
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        expect(ApiKey::query()->count())->toBe(0);

        // Di perusahaan sendiri, key dipaksa ke cabang operator.
        $own = postJson('/api/api-keys', ['name' => 'Sendiri', 'scopes' => ['products:read']], ['X-Company-Id' => (string) $companyA->id])
            ->assertCreated();
        expect($own->json('data.company_id'))->toBe($companyA->id);
        expect(ApiKey::query()->where('ulid', $own->json('data.ulid'))->value('branch_id'))->toBe($branchA1->id);
    });

    it('update mengubah nama/scope/allowed_fields tanpa mengganti kunci dan menolak data tidak valid', function () {
        apiKeyAdmin();
        [$apiKey] = makeKey(['scopes' => ['products:read'], 'allowed_fields' => []]);
        $hash = $apiKey->key_hash;

        putJson("/api/api-keys/{$apiKey->ulid}", ['name' => 'Nama Baru', 'rate_limit_per_minute' => 120])
            ->assertOk()->assertJsonPath('data.name', 'Nama Baru')->assertJsonMissingPath('plain_text_key');

        putJson("/api/api-keys/{$apiKey->ulid}", ['scopes' => ['products:read', 'stock:read']])->assertOk()
            ->assertJsonPath('data.allowed_fields.stock', ['product_code', 'product_name', 'warehouse_code', 'warehouse_name', 'balance_after', 'average_cost_after', 'last_movement_at']);

        putJson("/api/api-keys/{$apiKey->ulid}", ['scopes' => ['*']])->assertStatus(422);
        putJson("/api/api-keys/{$apiKey->ulid}", ['rate_limit_per_minute' => 100000])->assertStatus(422);

        expect($apiKey->refresh()->key_hash)->toBe($hash);
    });

    it('rotate memberi kunci baru sekali dan langsung mematikan kunci lama', function () {
        apiKeyAdmin();
        [$apiKey, $oldPlain] = makeKey();

        getJson('/api/external/v1/products', bearer($oldPlain))->assertOk();

        $rotated = postJson("/api/api-keys/{$apiKey->ulid}/rotate")->assertOk();
        $newPlain = $rotated->json('plain_text_key');

        expect($newPlain)->toMatch(ApiKey::KEY_PATTERN)->not->toBe($oldPlain)
            ->and($rotated->json('data'))->not->toHaveKey('key_hash');

        getJson('/api/external/v1/products', bearer($oldPlain))->assertStatus(401)->assertJsonPath('error_code', 'api_key.invalid');
        getJson('/api/external/v1/products', bearer($newPlain))->assertOk();
    });

    it('revoke mematikan kunci dan rotate/revoke ulang pada kunci tercabut ditolak 422', function () {
        apiKeyAdmin();
        [$apiKey, $plain] = makeKey();

        postJson("/api/api-keys/{$apiKey->ulid}/revoke")->assertOk()->assertJsonPath('data.status', 'revoked');

        getJson('/api/external/v1/products', bearer($plain))->assertStatus(401)->assertJsonPath('error_code', 'api_key.revoked');
        postJson("/api/api-keys/{$apiKey->ulid}/revoke")->assertStatus(422)->assertJsonPath('error_code', 'api_key.already_revoked');
        postJson("/api/api-keys/{$apiKey->ulid}/rotate")->assertStatus(422)->assertJsonPath('error_code', 'api_key.already_revoked');
    });

    it('delete menghapus key beserta usage log-nya', function () {
        apiKeyAdmin();
        [$apiKey, $plain] = makeKey();
        getJson('/api/external/v1/products', bearer($plain))->assertOk();
        expect(ApiKeyUsageLog::query()->where('api_key_id', $apiKey->id)->count())->toBe(1);

        deleteJson("/api/api-keys/{$apiKey->ulid}")->assertNoContent();

        expect(ApiKey::query()->whereKey($apiKey->id)->exists())->toBeFalse()
            ->and(ApiKeyUsageLog::query()->where('api_key_id', $apiKey->id)->count())->toBe(0);
    });

    it('usage-logs mengembalikan log pemakaian key', function () {
        apiKeyAdmin();
        [$apiKey, $plain] = makeKey();
        getJson('/api/external/v1/products', bearer($plain))->assertOk();
        getJson('/api/external/v1/stock-on-hand', bearer($plain))->assertOk();

        $logs = getJson("/api/api-keys/{$apiKey->ulid}/usage-logs")->assertOk();

        expect($logs->json('data'))->toHaveCount(2)
            ->and($logs->json('data.0'))->toHaveKeys(['method', 'path', 'status_code', 'ip_address', 'duration_ms', 'created_at'])
            ->and($logs->json('data.*.path'))->toContain('/api/external/v1/products');
    });

    it('menolak operator tanpa izin dengan 403', function () {
        Sanctum::actingAs(apiKeyOperator(null, ['api_key']), ['*']);
        [$apiKey] = makeKey();

        postJson('/api/api-keys', ['name' => 'X', 'scopes' => ['products:read']])->assertForbidden();
        postJson("/api/api-keys/{$apiKey->ulid}/rotate")->assertForbidden();
        postJson("/api/api-keys/{$apiKey->ulid}/revoke")->assertForbidden();
        deleteJson("/api/api-keys/{$apiKey->ulid}")->assertForbidden();
    });

    it('mengisolasi admin lintas perusahaan dan lintas cabang dengan 404 seragam', function () {
        $foreign = tenant();
        $foreignKey = ApiKey::factory()->create(['company_id' => $foreign['company']->id]);

        apiKeyAdmin();
        $ownBranch = Branch::factory()->create(['company_id' => defaultCompany()->id]);
        $otherBranch = Branch::factory()->create(['company_id' => defaultCompany()->id]);
        $otherBranchKey = ApiKey::factory()->create(['branch_id' => $otherBranch->id]);

        getJson("/api/api-keys/{$foreignKey->ulid}")->assertNotFound();
        putJson("/api/api-keys/{$foreignKey->ulid}", ['scopes' => ['*']])->assertNotFound();
        postJson("/api/api-keys/{$foreignKey->ulid}/rotate")->assertNotFound();
        deleteJson("/api/api-keys/{$foreignKey->ulid}")->assertNotFound();
        expect(collect(getJson('/api/api-keys')->json('data'))->pluck('ulid')->all())
            ->toBe([$otherBranchKey->ulid]);

        Sanctum::actingAs(apiKeyOperator($ownBranch->id), ['*']);
        getJson("/api/api-keys/{$otherBranchKey->ulid}")->assertNotFound();
        putJson("/api/api-keys/{$otherBranchKey->ulid}", ['scopes' => ['*']])->assertNotFound();
        expect(getJson('/api/api-keys')->json('data'))->toBe([]);
    });
});

describe('Autentikasi constant-time, status key, IP, throttle', function () {
    it('menerima Bearer dan X-API-Key, menolak kunci hilang/format salah/secret salah dengan 401', function () {
        [, $plain] = makeKey();

        getJson('/api/external/v1/products', bearer($plain))->assertOk();
        getJson('/api/external/v1/products', ['X-API-Key' => $plain])->assertOk();

        getJson('/api/external/v1/products')->assertStatus(401)->assertJsonPath('error_code', 'api_key.invalid');
        getJson('/api/external/v1/products', bearer('erp_live_bad'))->assertStatus(401);
        getJson('/api/external/v1/products', bearer(strtoupper($plain)))->assertStatus(401);
        getJson('/api/external/v1/products', bearer($plain . "\n"))->assertStatus(401);

        $tampered = substr($plain, 0, -1) . (str_ends_with($plain, 'a') ? 'b' : 'a');
        getJson('/api/external/v1/products', bearer($tampered))->assertStatus(401)->assertJsonPath('error_code', 'api_key.invalid');
    });

    it('menolak secret berbeda dengan prefix sama tanpa membocorkan bahwa prefix valid', function () {
        [, $plain] = makeKey();
        $prefix = substr($plain, 0, 17);
        $otherSecret = $prefix . '_' . str_repeat('0', 64);

        expect($otherSecret)->toMatch(ApiKey::KEY_PATTERN)->not->toBe($plain);

        $samePrefix = getJson('/api/external/v1/products', bearer($otherSecret))->assertStatus(401);
        $unknownPrefix = getJson('/api/external/v1/products', bearer('erp_live_ffffffff_' . str_repeat('0', 64)))->assertStatus(401);
        $missing = getJson('/api/external/v1/products')->assertStatus(401);

        // Badan respons identik: prefix valid tidak dapat dibedakan dari prefix tidak dikenal / kunci hilang.
        expect($samePrefix->getContent())->toBe($unknownPrefix->getContent())
            ->and($samePrefix->getContent())->toBe($missing->getContent())
            ->and($samePrefix->json('error_code'))->toBe('api_key.invalid');

        // Penolakan 401 tidak ditulis ke usage log dan tidak memasang header X-RateLimit-*.
        expect(ApiKeyUsageLog::query()->count())->toBe(0);
        $samePrefix->assertHeaderMissing('X-RateLimit-Limit')->assertHeaderMissing('X-RateLimit-Remaining');

        getJson('/api/external/v1/products', bearer($plain))->assertOk();
    });

    it('menjawab 401 revoked/expired/company_inactive cepat tanpa header X-RateLimit-* dan tanpa usage log', function () {
        [, $revoked] = makeKey(['revoked_at' => now()]);
        [, $expired] = makeKey(['expires_at' => now()->subMinute()]);
        $inactive = tenant();
        $inactive['company']->update(['is_active' => false]);
        [, $inactiveKey] = makeKey(['company_id' => $inactive['company']->id]);

        foreach ([$revoked, $expired, $inactiveKey] as $plain) {
            getJson('/api/external/v1/products', bearer($plain))->assertStatus(401)
                ->assertHeaderMissing('X-RateLimit-Limit')->assertHeaderMissing('X-RateLimit-Remaining');
        }

        expect(ApiKeyUsageLog::query()->count())->toBe(0);
    });

    it('membatasi penulisan usage log untuk penolakan IP 403 berulang', function () {
        [$apiKey, $plain] = makeKey(['allowed_ips' => ['203.0.113.0/24']]);

        for ($i = 0; $i < 12; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
                ->getJson('/api/external/v1/products', bearer($plain))
                ->assertForbidden()->assertJsonPath('error_code', 'api_key.ip_not_allowed');
        }

        $logged = ApiKeyUsageLog::query()->where('api_key_id', $apiKey->id)->where('status_code', 403)->count();
        expect($logged)->toBeGreaterThan(0)->toBeLessThan(12);

        // IP yang diizinkan tetap tercatat normal dan tidak ikut terbatasi.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->getJson('/api/external/v1/products', bearer($plain))->assertOk();
        expect(ApiKeyUsageLog::query()->where('api_key_id', $apiKey->id)->where('status_code', 200)->count())->toBe(1);
    });

    it('menolak method tulis di middleware untuk scope :read (defense-in-depth) dan mencatat durasi non-negatif', function () {
        [$apiKey, $plain] = makeKey(['scopes' => ['products:read']]);
        $middleware = app(AuthenticateScopedApiKey::class);

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $request = Request::create('/api/external/v1/products', $method, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain]);
            $response = $middleware->handle($request, fn () => response()->json(['reached' => true]), 'products:read');

            expect($response->getStatusCode())->toBe(405)
                ->and($response->headers->get('Allow'))->toBe('GET, HEAD')
                ->and(json_decode((string) $response->getContent(), true)['error_code'])->toBe('api_key.method_not_allowed');
        }

        $head = Request::create('/api/external/v1/products', 'HEAD', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain]);
        expect($middleware->handle($head, fn () => response()->json(['reached' => true]), 'products:read')->getStatusCode())->toBe(200)
            ->and(ApiKeyUsageLog::query()->where('api_key_id', $apiKey->id)->min('duration_ms'))->toBeGreaterThanOrEqual(0);
    });

    it('menolak key kedaluwarsa dan perusahaan nonaktif dengan 401, dan mengabaikan key milik user sanctum', function () {
        [, $expired] = makeKey(['expires_at' => now()->subMinute()]);
        getJson('/api/external/v1/products', bearer($expired))->assertStatus(401)->assertJsonPath('error_code', 'api_key.expired');

        $inactive = tenant();
        $inactive['company']->update(['is_active' => false]);
        [, $plain] = makeKey(['company_id' => $inactive['company']->id]);
        getJson('/api/external/v1/products', bearer($plain))->assertStatus(401)->assertJsonPath('error_code', 'api_key.company_inactive');

        Sanctum::actingAs(CreatesBranchScopedUser::make(null, ['product']), ['*']);
        getJson('/api/external/v1/products')->assertStatus(401);
    });

    it('menegakkan allowlist CIDR IPv4 dan IPv6 dengan 403', function () {
        [, $v4] = makeKey(['allowed_ips' => ['203.0.113.0/24']]);
        [, $v6] = makeKey(['allowed_ips' => ['2001:db8::/32']]);
        [, $single] = makeKey(['allowed_ips' => ['198.51.100.7']]);

        $call = fn (string $ip, string $plain) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->getJson('/api/external/v1/products', bearer($plain));

        $call('203.0.113.55', $v4)->assertOk();
        $call('203.0.114.1', $v4)->assertForbidden()->assertJsonPath('error_code', 'api_key.ip_not_allowed');
        $call('2001:db8:abcd::1', $v6)->assertOk();
        $call('2001:db9::1', $v6)->assertForbidden()->assertJsonPath('error_code', 'api_key.ip_not_allowed');
        $call('198.51.100.7', $single)->assertOk();
        $call('198.51.100.8', $single)->assertForbidden();
    });

    it('mengecualikan throttle:api dan memakai limiter per-key dengan 429 + header', function () {
        $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/external/v1/products');
        $resolved = app('router')->resolveMiddleware($route->gatherMiddleware(), $route->excludedMiddleware());

        expect(collect($resolved)->filter(fn ($m) => is_string($m) && str_starts_with($m, ThrottleRequests::class))->all())->toBe([])
            ->and($resolved)->toContain(AuthenticateScopedApiKey::class . ':products:read');

        [, $limited] = makeKey(['rate_limit_per_minute' => 2]);
        [, $other] = makeKey(['rate_limit_per_minute' => 2]);

        getJson('/api/external/v1/products', bearer($limited))->assertOk()
            ->assertHeader('X-RateLimit-Limit', '2')->assertHeader('X-RateLimit-Remaining', '1');
        getJson('/api/external/v1/products', bearer($limited))->assertOk()->assertHeader('X-RateLimit-Remaining', '0');

        $blocked = getJson('/api/external/v1/products', bearer($limited))->assertStatus(429)
            ->assertJsonPath('error_code', 'api_key.rate_limited')
            ->assertHeader('X-RateLimit-Limit', '2')->assertHeader('X-RateLimit-Remaining', '0');
        expect((int) $blocked->headers->get('Retry-After'))->toBeGreaterThan(0);

        getJson('/api/external/v1/products', bearer($other))->assertOk();
    });

    it('menolak scope yang kurang dengan 403 dan hanya membuka endpoint sesuai scope', function () {
        [, $plain] = makeKey(['scopes' => ['products:read'], 'allowed_fields' => []]);

        getJson('/api/external/v1/products', bearer($plain))->assertOk();
        foreach (['sales-orders', 'customer-invoices', 'stock-on-hand'] as $path) {
            getJson("/api/external/v1/{$path}", bearer($plain))->assertForbidden()->assertJsonPath('error_code', 'api_key.insufficient_scope');
        }
    });

    it('mengisi last_used_at dan mencatat usage log tanpa mengubah updated_at', function () {
        [$apiKey, $plain] = makeKey();
        $updatedAt = $apiKey->updated_at;

        $this->travel(5)->minutes();
        getJson('/api/external/v1/products', bearer($plain))->assertOk();

        $apiKey->refresh();
        expect($apiKey->last_used_at)->not->toBeNull()
            ->and($apiKey->updated_at->equalTo($updatedAt))->toBeTrue()
            ->and(ApiKeyUsageLog::query()->where('api_key_id', $apiKey->id)->where('status_code', 200)->exists())->toBeTrue();
    });
});

describe('Endpoint baca eksternal v1: isolasi & non-PII', function () {
    it('produk: identifier code, field non-PII, dan isolasi perusahaan/cabang 404', function () {
        $own = defaultCompany();
        $branchA = Branch::factory()->create(['company_id' => $own->id]);
        $branchB = Branch::factory()->create(['company_id' => $own->id]);
        $foreign = tenant();

        Product::factory()->create(['code' => 'PRD-A', 'company_id' => $own->id, 'branch_id' => $branchA->id, 'status' => 'active']);
        Product::factory()->create(['code' => 'PRD-B', 'company_id' => $own->id, 'branch_id' => $branchB->id]);
        Product::factory()->create(['code' => 'PRD-SHARED', 'company_id' => $own->id, 'branch_id' => null]);
        Product::factory()->create(['code' => 'PRD-FOREIGN', 'company_id' => $foreign['company']->id, 'branch_id' => null]);

        [, $companyKey] = makeKey();
        [, $branchKey] = makeKey(['branch_id' => $branchA->id]);

        $codes = collect(getJson('/api/external/v1/products', bearer($companyKey))->assertOk()->json('data'))->pluck('code');
        expect($codes->all())->toBe(['PRD-A', 'PRD-B', 'PRD-SHARED']);

        $branchCodes = collect(getJson('/api/external/v1/products', bearer($branchKey))->json('data'))->pluck('code');
        expect($branchCodes->all())->toBe(['PRD-A', 'PRD-SHARED']);

        $row = getJson('/api/external/v1/products/PRD-A', bearer($companyKey))->assertOk()->json('data');
        expect(array_keys($row))->toBe(['code', 'name', 'type', 'category_name', 'unit_name', 'selling_price', 'cost', 'is_active', 'updated_at'])
            ->and($row['is_active'])->toBeTrue();

        getJson('/api/external/v1/products/PRD-FOREIGN', bearer($companyKey))->assertNotFound();
        getJson('/api/external/v1/products/PRD-B', bearer($branchKey))->assertNotFound();
        getJson('/api/external/v1/products/' . Product::query()->where('code', 'PRD-A')->value('id'), bearer($companyKey))->assertNotFound();
    });

    it('produk: kode yang sama di dua perusahaan mengembalikan produk pemilik key', function () {
        $foreign = tenant()['company'];
        Product::factory()->create(['code' => 'PRD-SAMA', 'name' => 'Meja Perusahaan Lain', 'company_id' => $foreign->id, 'branch_id' => null]);
        Product::factory()->create(['code' => 'PRD-SAMA', 'name' => 'Meja Sendiri', 'company_id' => defaultCompany()->id, 'branch_id' => null]);

        [, $ownKey] = makeKey();
        [, $foreignKey] = makeKey(['company_id' => $foreign->id]);

        getJson('/api/external/v1/products/PRD-SAMA', bearer($ownKey))->assertOk()->assertJsonPath('data.name', 'Meja Sendiri');
        getJson('/api/external/v1/products/PRD-SAMA', bearer($foreignKey))->assertOk()->assertJsonPath('data.name', 'Meja Perusahaan Lain');
    });

    it('produk: allowed_fields membatasi keluaran tetapi code selalu ada', function () {
        Product::factory()->create(['code' => 'PRD-X', 'company_id' => defaultCompany()->id, 'branch_id' => null]);
        [, $plain] = makeKey(['allowed_fields' => ['products' => ['code', 'name']]]);

        $row = getJson('/api/external/v1/products/PRD-X', bearer($plain))->assertOk()->json('data');

        expect(array_keys($row))->toBe(['code', 'name']);
    });

    it('sales orders: identifier ulid, field non-PII, dan isolasi perusahaan/cabang 404', function () {
        $own = defaultCompany();
        $branchA = Branch::factory()->create(['company_id' => $own->id]);
        $branchB = Branch::factory()->create(['company_id' => $own->id]);
        $foreign = tenant();

        $mine = SalesOrder::factory()->create(['company_id' => $own->id, 'branch_id' => $branchA->id, 'grand_total' => '1500000.00']);
        $sameCompanyOtherBranch = SalesOrder::factory()->create(['company_id' => $own->id, 'branch_id' => $branchB->id]);
        $theirs = SalesOrder::factory()->create(['company_id' => $foreign['company']->id, 'branch_id' => $foreign['branch']->id]);

        [, $companyKey] = makeKey();
        [, $branchKey] = makeKey(['branch_id' => $branchA->id]);

        $list = collect(getJson('/api/external/v1/sales-orders', bearer($companyKey))->assertOk()->json('data'))->pluck('ulid');
        expect($list->all())->toContain($mine->ulid, $sameCompanyOtherBranch->ulid)->not->toContain($theirs->ulid);

        $row = getJson("/api/external/v1/sales-orders/{$mine->ulid}", bearer($companyKey))->assertOk()->json('data');
        expect(array_keys($row))->toBe(['ulid', 'order_number', 'order_date', 'delivery_date', 'status', 'currency_code', 'subtotal', 'tax_amount', 'total_amount', 'branch_name', 'updated_at'])
            ->and($row['total_amount'])->toBe('1500000.00')
            ->and($row)->not->toHaveKeys(['id', 'customer_id', 'notes', 'created_by']);

        getJson("/api/external/v1/sales-orders/{$theirs->ulid}", bearer($companyKey))->assertNotFound();
        getJson("/api/external/v1/sales-orders/{$sameCompanyOtherBranch->ulid}", bearer($branchKey))->assertNotFound();
        getJson("/api/external/v1/sales-orders/{$mine->id}", bearer($companyKey))->assertNotFound();
    });

    it('customer invoices: identifier invoice_number, field non-PII, dan isolasi perusahaan/cabang 404', function () {
        $own = defaultCompany();
        $branchA = Branch::factory()->create(['company_id' => $own->id]);
        $branchB = Branch::factory()->create(['company_id' => $own->id]);
        $foreign = tenant();

        $mine = CustomerInvoice::factory()->create([
            'invoice_number' => 'INV-2026-0001', 'company_id' => $own->id, 'branch_id' => $branchA->id,
            'status' => 'sent', 'grand_total' => '1000.00', 'amount_received' => '250.00', 'amount_due' => '750.00',
        ]);
        CustomerInvoice::factory()->create(['invoice_number' => 'INV-2026-0002', 'company_id' => $own->id, 'branch_id' => $branchB->id, 'status' => 'sent']);
        CustomerInvoice::factory()->create(['invoice_number' => 'INV-2026-0003', 'company_id' => $foreign['company']->id, 'branch_id' => $foreign['branch']->id, 'status' => 'sent']);
        CustomerInvoice::factory()->create(['invoice_number' => null, 'company_id' => $own->id, 'branch_id' => $branchA->id, 'status' => 'draft']);

        [, $companyKey] = makeKey();
        [, $branchKey] = makeKey(['branch_id' => $branchA->id]);

        $numbers = collect(getJson('/api/external/v1/customer-invoices', bearer($companyKey))->assertOk()->json('data'))->pluck('invoice_number');
        expect($numbers->sort()->values()->all())->toBe(['INV-2026-0001', 'INV-2026-0002']);

        $row = getJson('/api/external/v1/customer-invoices/INV-2026-0001', bearer($companyKey))->assertOk()->json('data');
        expect(array_keys($row))->toBe(['invoice_number', 'invoice_date', 'due_date', 'status', 'currency_code', 'subtotal', 'tax_amount', 'total_amount', 'paid_amount', 'outstanding_amount', 'updated_at'])
            ->and($row['paid_amount'])->toBe('250.00')
            ->and($row['outstanding_amount'])->toBe('750.00')
            ->and($row)->not->toHaveKeys(['id', 'customer_id', 'notes', 'created_by']);

        getJson('/api/external/v1/customer-invoices/INV-2026-0003', bearer($companyKey))->assertNotFound();
        getJson('/api/external/v1/customer-invoices/INV-2026-0002', bearer($branchKey))->assertNotFound();
        getJson("/api/external/v1/customer-invoices/{$mine->id}", bearer($companyKey))->assertNotFound();
    });

    it('stock-on-hand: saldo movement terbaru per (gudang, produk) dengan product_code + warehouse_code dan isolasi', function () {
        $own = defaultCompany();
        $branchA = Branch::factory()->create(['company_id' => $own->id]);
        $branchB = Branch::factory()->create(['company_id' => $own->id]);
        $whA = Warehouse::factory()->create(['branch_id' => $branchA->id, 'company_id' => $own->id, 'code' => 'WH-A']);
        $whB = Warehouse::factory()->create(['branch_id' => $branchB->id, 'company_id' => $own->id, 'code' => 'WH-B']);
        $foreign = tenant();
        $product = Product::factory()->create(['code' => 'PRD-STK', 'company_id' => $own->id]);
        $foreignProduct = Product::factory()->create(['code' => 'PRD-FRG', 'company_id' => $foreign['company']->id]);

        $movement = function (Product $p, Warehouse $w, Company $c, string $balance, string $at) {
            return StockMovement::factory()->create([
                'product_id' => $p->id, 'warehouse_id' => $w->id, 'company_id' => $c->id,
                'balance_after' => $balance, 'average_cost_after' => '10.00', 'moved_at' => $at,
            ]);
        };

        $movement($product, $whA, $own, '5.00', '2026-01-01 08:00:00');
        $movement($product, $whA, $own, '9.00', '2026-01-02 08:00:00');
        $movement($product, $whB, $own, '3.00', '2026-01-01 08:00:00');
        $movement($foreignProduct, $foreign['warehouse'], $foreign['company'], '77.00', '2026-01-01 08:00:00');

        [, $companyKey] = makeKey();
        [, $branchKey] = makeKey(['branch_id' => $branchA->id]);

        $rows = getJson('/api/external/v1/stock-on-hand', bearer($companyKey))->assertOk()->json('data');
        expect($rows)->toHaveCount(2)
            ->and(array_keys($rows[0]))->toBe(['product_code', 'product_name', 'warehouse_code', 'warehouse_name', 'balance_after', 'average_cost_after', 'last_movement_at'])
            ->and(collect($rows)->pluck('balance_after', 'warehouse_code')->all())->toBe(['WH-A' => '9.00', 'WH-B' => '3.00'])
            ->and(collect($rows)->pluck('product_code')->unique()->all())->toBe(['PRD-STK']);

        $branchRows = getJson('/api/external/v1/stock-on-hand', bearer($branchKey))->json('data');
        expect(collect($branchRows)->pluck('warehouse_code')->all())->toBe(['WH-A']);

        $filtered = getJson('/api/external/v1/stock-on-hand?warehouse_code=WH-B', bearer($companyKey))->json('data');
        expect($filtered)->toHaveCount(1);
    });

    it('tidak membocorkan kolom PII/internal pada respons eksternal mana pun (data nyata di setiap resource)', function () {
        $company = defaultCompany();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id, 'company_id' => $company->id]);
        $product = Product::factory()->create(['company_id' => $company->id]);
        SalesOrder::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        CustomerInvoice::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'invoice_number' => 'INV-PII-0001', 'status' => 'sent']);
        StockMovement::factory()->create([
            'product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'company_id' => $company->id,
            'balance_after' => '4.00', 'average_cost_after' => '10.00', 'moved_at' => '2026-01-01 08:00:00',
        ]);
        [, $plain] = makeKey();

        foreach (['products', 'sales-orders', 'stock-on-hand', 'customer-invoices'] as $path) {
            $response = getJson("/api/external/v1/{$path}", bearer($plain))->assertOk();

            expect($response->json('data'))->not->toBeEmpty("resource {$path} harus berisi baris nyata");

            $body = $response->getContent();

            foreach (['npwp', 'nik', 'email', 'phone', 'salary', 'bank_account', 'customer_id', 'created_by', 'notes'] as $forbidden) {
                expect($body)->not->toContain('"' . $forbidden . '"');
            }
        }
    });

    it('baris produk/SO/invoice tetap terbentuk (tanpa error) saat relasi atau tanggal opsional bernilai null', function () {
        [$apiKey] = makeKey();
        $controller = app(ExternalApiController::class);
        $call = fn (string $method, mixed ...$args) => (new ReflectionMethod($controller, $method))->invoke($controller, $apiKey, ...$args);

        $product = Product::factory()->make(['code' => 'PRD-NULL'])->setRelation('category', null)->setRelation('unit', null);
        $row = $call('productRow', $product);
        expect($row['category_name'])->toBeNull()->and($row['unit_name'])->toBeNull();

        $order = SalesOrder::factory()->make(['order_date' => null])->setRelation('branch', null);
        $row = $call('salesOrderRow', $order);
        expect($row['order_date'])->toBeNull()->and($row['branch_name'])->toBeNull();

        $invoice = CustomerInvoice::factory()->make(['invoice_date' => null, 'due_date' => null]);
        $row = $call('invoiceRow', $invoice);
        expect($row['invoice_date'])->toBeNull()->and($row['due_date'])->toBeNull();
    });

    it('menolak (401) key yang relasi perusahaannya hilang tanpa HTTP 500', function () {
        $apiKey = ApiKey::factory()->make(['revoked_at' => null, 'expires_at' => null])->setRelation('company', null);
        $middleware = new ReflectionMethod(AuthenticateScopedApiKey::class, 'checkUsable');
        $response = $middleware->invoke(new AuthenticateScopedApiKey, $apiKey);

        expect($response->getStatusCode())->toBe(401)
            ->and($response->getData(true)['error_code'])->toBe('api_key.company_inactive');
    });

    it('mengabaikan upaya pelebaran cakupan lewat ?company_id, ?branch_id, dan header X-Company-Id', function () {
        $own = defaultCompany();
        $branchA = Branch::factory()->create(['company_id' => $own->id]);
        $branchB = Branch::factory()->create(['company_id' => $own->id]);
        $foreign = tenant();

        $mine = SalesOrder::factory()->create(['company_id' => $own->id, 'branch_id' => $branchA->id]);
        $sameCompanyOtherBranch = SalesOrder::factory()->create(['company_id' => $own->id, 'branch_id' => $branchB->id]);
        $theirs = SalesOrder::factory()->create(['company_id' => $foreign['company']->id, 'branch_id' => $foreign['branch']->id]);
        Product::factory()->create(['code' => 'PRD-OWN', 'company_id' => $own->id, 'branch_id' => $branchA->id]);
        Product::factory()->create(['code' => 'PRD-OTHER-BRANCH', 'company_id' => $own->id, 'branch_id' => $branchB->id]);
        Product::factory()->create(['code' => 'PRD-FOREIGN', 'company_id' => $foreign['company']->id, 'branch_id' => null]);

        [, $branchKey] = makeKey(['branch_id' => $branchA->id]);
        $foreignHeader = ['X-Company-Id' => (string) $foreign['company']->id];

        $orders = fn (string $query, array $headers) => collect(
            getJson('/api/external/v1/sales-orders' . $query, [...bearer($branchKey), ...$headers])->assertOk()->json('data'),
        )->pluck('ulid')->all();

        foreach ([
            ['', $foreignHeader],
            ["?company_id={$foreign['company']->id}", []],
            ["?branch_id={$branchB->id}", []],
            ["?company_id={$foreign['company']->id}&branch_id={$foreign['branch']->id}", $foreignHeader],
        ] as [$query, $headers]) {
            expect($orders($query, $headers))->toBe([$mine->ulid])
                ->and($orders($query, $headers))->not->toContain($theirs->ulid, $sameCompanyOtherBranch->ulid);
        }

        $codes = collect(getJson("/api/external/v1/products?company_id={$foreign['company']->id}&branch_id={$branchB->id}", [...bearer($branchKey), ...$foreignHeader])
            ->assertOk()->json('data'))->pluck('code')->all();
        expect($codes)->toBe(['PRD-OWN']);

        getJson("/api/external/v1/sales-orders/{$theirs->ulid}", [...bearer($branchKey), ...$foreignHeader])->assertNotFound();
    });

    it('menolak method tulis yang tidak didukung dengan 405 dan kunci baca-saja ditolak 403 di endpoint tulis', function () {
        [, $plain] = makeKey();
        $order = SalesOrder::factory()->create(['company_id' => defaultCompany()->id, 'branch_id' => Branch::factory()->create(['company_id' => defaultCompany()->id])->id]);

        // Endpoint tulis baru (Issue #2306) ada, tetapi kunci baca-saja ditolak 403 insufficient_scope.
        foreach ([['POST', 'products'], ['PATCH', 'products/ANY-CODE'], ['POST', 'sales-orders']] as [$verb, $path]) {
            $this->json($verb, "/api/external/v1/{$path}", [], bearer($plain))
                ->assertStatus(403)
                ->assertJsonPath('error_code', 'api_key.insufficient_scope');
        }

        foreach (['products', 'sales-orders', 'customer-invoices', 'stock-on-hand', "sales-orders/{$order->ulid}", 'products/ANY-CODE'] as $path) {
            foreach (['put', 'delete'] as $verb) {
                $this->json(strtoupper($verb), "/api/external/v1/{$path}", [], bearer($plain))->assertStatus(405);
            }
        }

        foreach (['customer-invoices', 'stock-on-hand', "sales-orders/{$order->ulid}"] as $path) {
            foreach (['post', 'patch'] as $verb) {
                $this->json(strtoupper($verb), "/api/external/v1/{$path}", [], bearer($plain))->assertStatus(405);
            }
        }

        $this->json('PATCH', '/api/external/v1/products', [], bearer($plain))->assertStatus(405);
        $this->json('POST', '/api/external/v1/products/ANY-CODE', [], bearer($plain))->assertStatus(405);
        $this->json('PATCH', '/api/external/v1/sales-orders', [], bearer($plain))->assertStatus(405);

        expect(SalesOrder::query()->whereKey($order->id)->exists())->toBeTrue();
    });
});

describe('Pruner usage log', function () {
    it('menghapus log lebih tua dari retensi config dan menyisakan yang baru', function () {
        $apiKey = ApiKey::factory()->create();
        $make = fn (int $daysAgo) => ApiKeyUsageLog::factory()->create([
            'api_key_id' => $apiKey->id, 'company_id' => $apiKey->company_id, 'created_at' => now()->subDays($daysAgo),
        ]);

        $old = $make(120);
        $edge = $make(91);
        $fresh = $make(10);

        config(['api_keys.usage_log_retention_days' => 90]);
        artisan('api-keys:prune-usage-logs')->assertSuccessful();

        expect(ApiKeyUsageLog::query()->whereKey($old->id)->exists())->toBeFalse()
            ->and(ApiKeyUsageLog::query()->whereKey($edge->id)->exists())->toBeFalse()
            ->and(ApiKeyUsageLog::query()->whereKey($fresh->id)->exists())->toBeTrue();
    });

    it('opsi --days menimpa retensi dan menghapus dalam beberapa batch', function () {
        $apiKey = ApiKey::factory()->create();
        $rows = collect(range(1, 1005))->map(fn (int $i) => [
            'api_key_id' => $apiKey->id, 'company_id' => $apiKey->company_id, 'method' => 'GET',
            'path' => '/api/external/v1/products', 'status_code' => 200, 'created_at' => now()->subDays(40),
        ])->all();
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('api_key_usage_logs')->insert($chunk);
        }
        ApiKeyUsageLog::factory()->create(['api_key_id' => $apiKey->id, 'company_id' => $apiKey->company_id, 'created_at' => now()->subDays(5)]);

        artisan('api-keys:prune-usage-logs', ['--days' => 30])->assertSuccessful();

        expect(ApiKeyUsageLog::query()->where('api_key_id', $apiKey->id)->count())->toBe(1);
    });

    it('terjadwal harian', function () {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'api-keys:prune-usage-logs'));

        expect($events)->toHaveCount(1)
            ->and($events->first()->expression)->toBe('0 0 * * *')
            ->and(class_exists(PruneApiKeyUsageLogsCommand::class))->toBeTrue();
    });
});
