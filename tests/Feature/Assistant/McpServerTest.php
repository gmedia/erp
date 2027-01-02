<?php

use App\Http\Middleware\AuthenticateScopedApiKey;
use App\Models\ApiKey;
use App\Models\ApiKeyUsageLog;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\SalesOrder;
use App\Models\User;
use App\Providers\AssistantServiceProvider;
use App\Support\ApiKeys\ApiKeyScopes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('assistant');

beforeEach(function (): void {
    Cache::flush();
});

/**
 * Buat user dengan employee, penempatan aktif pada perusahaan/cabang tertentu, dan izin RBAC.
 *
 * @param  list<string>  $permissions
 */
function mcpUser(Company $company, ?Branch $branch, array $permissions): User
{
    $user = User::factory()->create(['name' => 'Rahmawati Admin']);
    $employee = Employee::factory()->create(['user_id' => $user->id, 'name' => 'Rahmawati Admin']);

    Employment::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'employee_id' => $employee->id,
        'is_current' => true,
        'employment_status' => 'active',
    ]);

    $permissionIds = array_map(
        fn (string $name): int => Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id,
        $permissions,
    );

    $employee->permissions()->sync($permissionIds);

    return $user->refresh();
}

/**
 * @param  array<string, mixed>  $attributes
 * @return array{0: ApiKey, 1: string}
 */
function mcpKey(User $owner, Company $company, ?Branch $branch = null, array $attributes = []): array
{
    return ApiKey::factory()->createWithPlain([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'created_by' => $owner->id,
        'scopes' => [ApiKeyScopes::MCP_READ],
        'allowed_fields' => [],
        ...$attributes,
    ]);
}

/**
 * @return array<string, string>
 */
function mcpHeaders(string $plainKey): array
{
    return ['Authorization' => 'Bearer ' . $plainKey];
}

function defaultMcpCompany(): Company
{
    return Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
}

describe('Opt-in flag, autentikasi API key, dan pembatasan method', function (): void {
    it('mengembalikan HTTP 404 saat MCP_ENABLED=false tanpa mengekspos auth atau mencatat usage log', function (): void {
        config(['mcp.enabled' => false]);

        $company = defaultMcpCompany();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = mcpUser($company, $branch, ['sales_order']);
        [$apiKey, $plain] = mcpKey($user, $company);

        postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
        ], mcpHeaders($plain))->assertNotFound();

        postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'ping',
        ])->assertNotFound();

        expect(ApiKeyUsageLog::query()->where('api_key_id', $apiKey->id)->count())->toBe(0);
    });

    it('menolak key hilang, tidak valid, dicabut, kedaluwarsa, atau tanpa scope mcp:read', function (): void {
        config(['mcp.enabled' => true]);

        $company = defaultMcpCompany();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = mcpUser($company, $branch, ['sales_order']);

        postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])
            ->assertUnauthorized()
            ->assertJsonPath('error_code', 'api_key.invalid');

        [, $revoked] = mcpKey($user, $company, attributes: ['revoked_at' => now()]);
        postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], mcpHeaders($revoked))
            ->assertUnauthorized()
            ->assertJsonPath('error_code', 'api_key.revoked');

        [, $expired] = mcpKey($user, $company, attributes: ['expires_at' => now()->subMinute()]);
        postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], mcpHeaders($expired))
            ->assertUnauthorized()
            ->assertJsonPath('error_code', 'api_key.expired');

        [, $wrongScope] = mcpKey($user, $company, attributes: ['scopes' => [ApiKeyScopes::PRODUCTS_READ]]);
        postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], mcpHeaders($wrongScope))
            ->assertForbidden()
            ->assertJsonPath('error_code', 'api_key.insufficient_scope');
    });

    it('hanya mengizinkan POST pada middleware api.key:mcp:read dan menolak method lain dengan 405', function (): void {
        config(['mcp.enabled' => true]);

        $company = defaultMcpCompany();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = mcpUser($company, $branch, ['sales_order']);
        [, $plain] = mcpKey($user, $company);

        $middleware = app(AuthenticateScopedApiKey::class);

        foreach (['GET', 'HEAD', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $request = Request::create('/api/mcp', $method, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain]);
            $response = $middleware->handle($request, fn () => response()->json(['ok' => true]), ApiKeyScopes::MCP_READ);

            expect($response->getStatusCode())->toBe(405)
                ->and($response->headers->get('Allow'))->toBe('POST')
                ->and(json_decode((string) $response->getContent(), true)['error_code'])->toBe('api_key.method_not_allowed');
        }
    });

    it('menegakkan rate limit per API key pada endpoint MCP', function (): void {
        config(['mcp.enabled' => true]);

        $company = defaultMcpCompany();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = mcpUser($company, $branch, ['sales_order']);
        [, $plain] = mcpKey($user, $company, attributes: ['rate_limit_per_minute' => 2]);

        $payload = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];

        postJson('/api/mcp', $payload, mcpHeaders($plain))->assertOk();
        postJson('/api/mcp', $payload, mcpHeaders($plain))->assertOk();
        postJson('/api/mcp', $payload, mcpHeaders($plain))
            ->assertStatus(429)
            ->assertJsonPath('error_code', 'api_key.rate_limited');
    });

    it('menolak key dengan pemilik hilang, nonaktif, atau di luar perusahaan key', function (): void {
        config(['mcp.enabled' => true]);

        $companyA = defaultMcpCompany();
        $companyB = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id]);

        [, $orphanPlain] = ApiKey::factory()->createWithPlain([
            'company_id' => $companyA->id,
            'created_by' => null,
            'scopes' => [ApiKeyScopes::MCP_READ],
            'allowed_fields' => [],
        ]);

        postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], mcpHeaders($orphanPlain))
            ->assertForbidden()
            ->assertJsonPath('error_code', 'permission.denied');

        $terminatedUser = mcpUser($companyA, $branchA, ['sales_order']);
        Employment::query()
            ->where('employee_id', $terminatedUser->employee->id)
            ->update(['employment_status' => 'terminated', 'is_current' => false]);
        [, $terminatedPlain] = mcpKey($terminatedUser, $companyA);

        postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping'], mcpHeaders($terminatedPlain))
            ->assertForbidden()
            ->assertJsonPath('error_code', 'permission.denied');

        $userA = mcpUser($companyA, $branchA, ['sales_order']);
        [, $foreignOwnerPlain] = mcpKey($userA, $companyB);

        postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping'], mcpHeaders($foreignOwnerPlain))
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
    });
});

describe('Protokol JSON-RPC 2.0 MCP dan validasi envelope', function (): void {
    it('melayani initialize, notifications/initialized, dan ping sesuai spesifikasi MCP', function (): void {
        config(['mcp.enabled' => true]);

        $company = defaultMcpCompany();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = mcpUser($company, $branch, ['sales_order']);
        [, $plain] = mcpKey($user, $company);

        postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-03-26'],
        ], mcpHeaders($plain))
            ->assertOk()
            ->assertJsonPath('jsonrpc', '2.0')
            ->assertJsonPath('id', 1)
            ->assertJsonPath('result.protocolVersion', '2025-03-26')
            ->assertJsonPath('result.capabilities.tools.listChanged', false)
            ->assertJsonPath('result.serverInfo.name', 'erp-mcp');

        $this->post('/api/mcp', [], [
            'Authorization' => 'Bearer ' . $plain,
            'Content-Type' => 'application/json',
        ])->assertStatus(200);

        $notifResponse = $this->call(
            'POST',
            '/api/mcp',
            [],
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'CONTENT_TYPE' => 'application/json'],
            json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], JSON_THROW_ON_ERROR),
        );
        expect($notifResponse->getStatusCode())->toBe(202)
            ->and($notifResponse->getContent())->toBe('');

        $ping = postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 'ping-1',
            'method' => 'ping',
        ], mcpHeaders($plain))->assertOk();

        expect($ping->getContent())->toContain('"result":{}')
            ->and($ping->json('id'))->toBe('ping-1');
    });

    it('mengembalikan kode error JSON-RPC -32700, -32600, -32601, dan -32602 untuk envelope cacat', function (): void {
        config(['mcp.enabled' => true]);

        $company = defaultMcpCompany();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = mcpUser($company, $branch, ['sales_order']);
        [, $plain] = mcpKey($user, $company);

        $parseError = $this->call(
            'POST',
            '/api/mcp',
            [],
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain, 'CONTENT_TYPE' => 'application/json'],
            '{invalid-json',
        );
        expect($parseError->getStatusCode())->toBe(400)
            ->and(json_decode((string) $parseError->getContent(), true)['error']['code'])->toBe(-32700);

        postJson('/api/mcp', ['jsonrpc' => '1.0', 'id' => 10, 'method' => 'ping'], mcpHeaders($plain))
            ->assertOk()
            ->assertJsonPath('id', 10)
            ->assertJsonPath('error.code', -32600);

        postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 11], mcpHeaders($plain))
            ->assertOk()
            ->assertJsonPath('id', 11)
            ->assertJsonPath('error.code', -32600);

        postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 12, 'method' => 'resources/read'], mcpHeaders($plain))
            ->assertOk()
            ->assertJsonPath('id', 12)
            ->assertJsonPath('error.code', -32601);

        postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 13, 'method' => 'tools/list', 'params' => 'bad'], mcpHeaders($plain))
            ->assertOk()
            ->assertJsonPath('id', 13)
            ->assertJsonPath('error.code', -32602);
    });
});

describe('Allowlist read-only ketat, RBAC, isolasi tenant, sanitasi PII, dan audit', function (): void {
    it('config mcp.allowed_tools hanya memuat 22 tool F1 dan nol tool draft', function (): void {
        $allowed = config('mcp.allowed_tools');

        expect($allowed)->toBeArray()->toHaveCount(count(AssistantServiceProvider::F1_TOOLS));

        foreach ($allowed as $name) {
            expect(str_starts_with($name, 'draft_'))->toBeFalse();
        }
    });

    it('tools/list hanya menampilkan tool baca yang diotorisasi untuk pemilik kunci tanpa satu pun draft_*', function (): void {
        config(['mcp.enabled' => true]);

        $company = defaultMcpCompany();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = mcpUser($company, $branch, ['sales_order', 'sales_order.create', 'stock_monitor', 'vehicle_loan.request']);
        [, $plain] = mcpKey($user, $company);

        $response = postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ], mcpHeaders($plain))->assertOk();

        $names = collect($response->json('result.tools'))->pluck('name')->all();

        expect($names)->toContain('sales_order_status')
            ->and($names)->toContain('stock_on_hand')
            ->and($names)->toContain('search_user_guide')
            ->and($names)->not->toContain('payroll_summary')
            ->and($names)->not->toContain('draft_sales_order')
            ->and($names)->not->toContain('draft_vehicle_loan')
            ->and($names)->not->toContain('draft_purchase_request')
            ->and($names)->not->toContain('draft_sales_quotation');
    });

    it('menolak mutlak setiap tool draft_* maupun tool tak dikenal bahkan bila config diubah', function (): void {
        config([
            'mcp.enabled' => true,
            'mcp.allowed_tools' => ['sales_order_status', 'draft_sales_order'],
        ]);

        $company = defaultMcpCompany();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = mcpUser($company, $branch, ['sales_order', 'sales_order.create', 'vehicle_loan.request', 'purchase_request.create', 'sales_quotation.create']);
        [, $plain] = mcpKey($user, $company);

        $listNames = collect(postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ], mcpHeaders($plain))->assertOk()->json('result.tools'))->pluck('name')->all();

        expect($listNames)->not->toContain('draft_sales_order');

        foreach (['draft_vehicle_loan', 'draft_purchase_request', 'draft_sales_quotation', 'draft_sales_order', 'nonexistent_tool'] as $blocked) {
            postJson('/api/mcp', [
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/call',
                'params' => ['name' => $blocked, 'arguments' => []],
            ], mcpHeaders($plain))
                ->assertOk()
                ->assertJsonPath('error.code', -32602);
        }
    });

    it('menolak argumen company_id, mengisolasi data ke perusahaan API key, dan menyamarkan nama orang', function (): void {
        config([
            'mcp.enabled' => true,
            'mcp.pseudonymize_people' => true,
        ]);

        $companyA = defaultMcpCompany();
        $companyB = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id, 'name' => 'Cabang Alpha']);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id, 'name' => 'Cabang Beta']);

        $customerA = Customer::factory()->create(['company_id' => $companyA->id, 'name' => 'Budi Santoso']);
        $customerB = Customer::factory()->create(['company_id' => $companyB->id, 'name' => 'Siti Rahayu']);

        SalesOrder::factory()->create([
            'company_id' => $companyA->id,
            'branch_id' => $branchA->id,
            'customer_id' => $customerA->id,
            'order_number' => 'SO-MCP-A-001',
            'status' => 'confirmed',
        ]);
        SalesOrder::factory()->create([
            'company_id' => $companyB->id,
            'branch_id' => $branchB->id,
            'customer_id' => $customerB->id,
            'order_number' => 'SO-MCP-B-999',
            'status' => 'confirmed',
        ]);

        // Pemilik punya view_all_companies tetapi berada di companyA; kunci diikat ke companyB.
        $superAdmin = mcpUser($companyA, $branchA, ['sales_order', 'view_all_companies', 'view_all_branches']);
        [, $companyBKey] = mcpKey($superAdmin, $companyB);

        // Upaya override company_id selalu ditolak -32602.
        postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'sales_order_status',
                'arguments' => ['company_id' => $companyA->id],
            ],
        ], mcpHeaders($companyBKey))
            ->assertOk()
            ->assertJsonPath('error.code', -32602);

        $call = postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'sales_order_status',
                'arguments' => ['limit' => 10],
            ],
        ], mcpHeaders($companyBKey))->assertOk();

        expect($call->json('result.isError'))->toBeFalse();

        $text = (string) $call->json('result.content.0.text');
        $decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);

        expect($decoded['ok'])->toBeTrue()
            ->and($decoded['row_count'])->toBe(1)
            ->and($decoded['data']['sales_orders'][0]['so_number'])->toBe('SO-MCP-B-999')
            ->and($text)->not->toContain('SO-MCP-A-001')
            ->and($text)->not->toContain('Siti Rahayu')
            ->and($text)->not->toContain('Budi Santoso')
            ->and($decoded['data']['sales_orders'][0]['customer_name'])->toMatch('/^P\d+$/');
    });

    it('menegakkan branch_id pada API key terlingkup cabang dan menolak RBAC/cabang asing tanpa bocoran', function (): void {
        config(['mcp.enabled' => true]);

        $company = defaultMcpCompany();
        $branchA = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Cabang Satu']);
        $branchB = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Cabang Dua']);
        $customer = Customer::factory()->create(['company_id' => $company->id, 'name' => 'Pelanggan Cabang']);

        SalesOrder::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branchA->id,
            'customer_id' => $customer->id,
            'order_number' => 'SO-BR-A',
        ]);
        SalesOrder::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branchB->id,
            'customer_id' => $customer->id,
            'order_number' => 'SO-BR-B',
        ]);

        // Pemilik punya view_all_branches + view_all_companies + consolidation_report, namun key dikunci ke branchA.
        $user = mcpUser($company, $branchA, ['sales_order', 'view_all_branches', 'view_all_companies', 'consolidation_report']);
        [, $branchKey] = mcpKey($user, $company, $branchA);

        $ok = postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'sales_order_status', 'arguments' => []],
        ], mcpHeaders($branchKey))->assertOk();

        $okText = (string) $ok->json('result.content.0.text');
        expect($ok->json('result.isError'))->toBeFalse()
            ->and($okText)->toContain('SO-BR-A')
            ->and($okText)->not->toContain('SO-BR-B');

        $foreignBranch = postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'sales_order_status', 'arguments' => ['branch_id' => $branchB->id]],
        ], mcpHeaders($branchKey))->assertOk();

        expect($foreignBranch->json('result.isError'))->toBeTrue()
            ->and((string) $foreignBranch->json('result.content.0.text'))->toContain('"error":"denied"')
            ->and((string) $foreignBranch->json('result.content.0.text'))->not->toContain('SO-BR-B');

        $unauthorized = postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'payroll_summary', 'arguments' => ['year' => 2026]],
        ], mcpHeaders($branchKey))->assertOk();

        expect($unauthorized->json('result.isError'))->toBeTrue()
            ->and((string) $unauthorized->json('result.content.0.text'))->toContain('"error":"denied"');

        $consolidation = postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => ['name' => 'consolidation_summary', 'arguments' => []],
        ], mcpHeaders($branchKey))->assertOk();

        expect($consolidation->json('result.isError'))->toBeTrue()
            ->and((string) $consolidation->json('result.content.0.text'))->toContain('"error":"denied"');
    });

    it('menolak consolidation_summary untuk kunci MCP yang terikat perusahaan', function (): void {
        config(['mcp.enabled' => true]);

        $companyA = defaultMcpCompany();
        $companyB = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id]);

        // Pemilik memiliki kedua izin konsolidasi dan akses semua perusahaan, tetapi kunci terikat company B.
        $owner = mcpUser($companyA, $branchA, ['view_all_companies', 'consolidation_report']);
        [, $companyKey] = mcpKey($owner, $companyB);

        $list = postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ], mcpHeaders($companyKey))->assertOk();

        $names = collect($list->json('result.tools'))->pluck('name')->all();
        expect($names)->not->toContain('consolidation_summary');

        $call = postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'consolidation_summary', 'arguments' => []],
        ], mcpHeaders($companyKey))->assertOk();

        expect($call->json('result.isError'))->toBeTrue()
            ->and((string) $call->json('result.content.0.text'))->toContain('"error":"denied"')
            ->and((string) $call->json('result.content.0.text'))->not->toContain('consolidation_runs');
    });

    it('memotong payload melebihi max_result_bytes dengan tetap menghasilkan JSON valid dan mencatat audit teredaksi', function (): void {
        config([
            'mcp.enabled' => true,
            'mcp.max_result_bytes' => 1024,
        ]);

        Log::spy();

        $company = defaultMcpCompany();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $customer = Customer::factory()->create(['company_id' => $company->id, 'name' => 'PT Klien Besar']);

        for ($i = 1; $i <= 20; $i++) {
            SalesOrder::factory()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'customer_id' => $customer->id,
                'order_number' => sprintf('SO-TRUNC-%03d', $i),
                'notes' => str_repeat('Catatan panjang untuk pengujian pemotongan payload MCP ', 4),
            ]);
        }

        $user = mcpUser($company, $branch, ['sales_order']);
        [$apiKey, $plain] = mcpKey($user, $company);

        $response = postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 99,
            'method' => 'tools/call',
            'params' => [
                'name' => 'sales_order_status',
                'arguments' => ['search' => 'SO-TRUNC', 'limit' => 20],
            ],
        ], mcpHeaders($plain))->assertOk();

        $text = (string) $response->json('result.content.0.text');
        $decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);

        expect($response->json('result.isError'))->toBeFalse()
            ->and(strlen($text))->toBeLessThanOrEqual(1024)
            ->and($decoded['ok'])->toBeTrue()
            ->and($decoded['truncated'] ?? false)->toBeTrue();

        expect(ApiKeyUsageLog::query()->where('api_key_id', $apiKey->id)->where('status_code', 200)->count())->toBe(1);

        Log::shouldHaveReceived('info')
            ->once()
            ->withArgs(function (string $message, array $context) use ($apiKey, $plain): bool {
                $serialized = json_encode($context, JSON_THROW_ON_ERROR);

                return $message === 'mcp.rpc'
                    && $context['api_key_id'] === $apiKey->id
                    && $context['api_key_prefix'] === $apiKey->key_prefix
                    && $context['tool'] === 'sales_order_status'
                    && $context['status'] === 'ok'
                    && is_array($context['arguments']['search'] ?? null)
                    && array_key_exists('sha256_8', $context['arguments']['search'])
                    && ! str_contains($serialized, $plain)
                    && ! str_contains($serialized, $apiKey->key_hash)
                    && ! str_contains($serialized, 'SO-TRUNC');
            });
    });
});
