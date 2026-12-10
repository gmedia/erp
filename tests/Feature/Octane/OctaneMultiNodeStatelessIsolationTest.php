<?php

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Middleware\RejectRestrictedTokenOnGeneralApi;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Employment;
use App\Models\PosTerminal;
use App\Models\User;
use App\Models\Warehouse;
use App\Providers\AppServiceProvider;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Octane\Contracts\OperationTerminated;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Listeners\CreateConfigurationSandbox;
use Laravel\Octane\Listeners\FlushAuthenticationState;
use Laravel\Octane\Listeners\FlushLocaleState;
use Laravel\Octane\Listeners\FlushOnce;
use Laravel\Octane\Listeners\FlushSessionState;
use Laravel\Octane\Listeners\FlushTemporaryContainerInstances;
use Laravel\Octane\Listeners\GiveNewRequestInstanceToApplication;
use Laravel\Octane\Octane;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('octane');

/**
 * Satu batas request Octane: event terminasi lalu listener reset dari `config/octane.php`
 * dijalankan ulang sebelum request berikutnya pada worker yang sama (T5D-PR4, #1283).
 */
function octaneIsolationBoundary(): void
{
    $app = app();
    $request = Request::create('/__octane_boundary', 'GET');

    event(new RequestTerminated($app, $app, $request, new Response));
    event(new RequestReceived($app, $app, $request));
}

/**
 * @param  list<string>  $permissions
 * @return array{company: Company, branch: Branch, user: User, terminal: PosTerminal}
 */
function octaneIsolationWorld(string $name, array $permissions): array
{
    $company = Company::factory()->create(['name' => "PT {$name} Sejahtera", 'is_active' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id, 'name' => "Cabang {$name}"]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $terminal = PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'code' => "KSR-{$name}",
        'name' => "Kasir {$name}",
        'cash_drawer_account_id' => Account::factory()->create([
            'coa_version_id' => CoaVersion::factory()->create()->id,
        ])->id,
    ]);

    $user = createTestUserWithPermissions($permissions);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'user' => $user,
        'terminal' => $terminal,
    ];
}

/**
 * @param  list<string>  $abilities
 * @return array{Authorization: string}
 */
function octaneIsolationBearer(User $user, array $abilities = ['*']): array
{
    $token = $user->createToken('octane-' . $user->id, $abilities);

    return ['Authorization' => 'Bearer ' . $token->plainTextToken];
}

beforeEach(function () {
    Route::middleware(['api', 'auth:sanctum', RejectRestrictedTokenOnGeneralApi::class])
        ->get('api/_octane/probe', function (Request $request) {
            $user = $request->user('sanctum');
            $companyId = $request->attributes->get(CompanyScopeResolver::ATTRIBUTE);

            return response()->json([
                'user_id' => $user?->id,
                'company_id' => $companyId,
                'branch_id' => app(BranchScopeResolver::class)->resolve($user, null, companyId: $companyId),
                'view_all_companies' => $user?->employee?->hasPermission('view_all_companies') ?? false,
            ]);
        });
});

it('isolates company, branch, permission, guard, and POS state across sequential worker requests', function () {
    $alpha = octaneIsolationWorld('Alpha', ['view_all_companies', 'pos.operate']);
    $beta = octaneIsolationWorld('Beta', []);

    $alphaHeaders = octaneIsolationBearer($alpha['user']);
    $betaHeaders = octaneIsolationBearer($beta['user']);

    $posToken = $alpha['user']->createToken('octane-pos', ['pos:operate']);
    $posToken->accessToken->forceFill(['pos_terminal_id' => $alpha['terminal']->id])->save();
    $posHeaders = ['Authorization' => 'Bearer ' . $posToken->plainTextToken];

    getJson('/api/_octane/probe', $alphaHeaders)
        ->assertOk()
        ->assertJsonPath('user_id', $alpha['user']->id)
        ->assertJsonPath('company_id', $alpha['company']->id)
        ->assertJsonPath('branch_id', $alpha['branch']->id)
        ->assertJsonPath('view_all_companies', true);

    octaneIsolationBoundary();

    // User B tidak boleh mewarisi otorisasi perusahaan A dari request sebelumnya.
    getJson('/api/_octane/probe', $betaHeaders + ['X-Company-Id' => (string) $alpha['company']->id])
        ->assertForbidden();

    octaneIsolationBoundary();

    getJson('/api/_octane/probe', $betaHeaders)
        ->assertOk()
        ->assertJsonPath('user_id', $beta['user']->id)
        ->assertJsonPath('company_id', $beta['company']->id)
        ->assertJsonPath('branch_id', $beta['branch']->id)
        ->assertJsonPath('view_all_companies', false);

    octaneIsolationBoundary();

    // Guard auth harus di-flush: tanpa token tidak boleh mewarisi user B.
    getJson('/api/_octane/probe')->assertUnauthorized();

    octaneIsolationBoundary();

    // Token POS terbatas ditolak di API umum, bukan mewarisi user/perusahaan sebelumnya.
    getJson('/api/_octane/probe', $posHeaders)->assertForbidden();

    octaneIsolationBoundary();

    // Konteks POS selalu dikunci ke terminal pada token (perusahaan A), bukan tenant sebelumnya.
    getJson('/api/pos/v1/profile', $posHeaders)
        ->assertOk()
        ->assertJsonPath('data.company.id', $alpha['company']->id)
        ->assertJsonPath('data.branch.id', $alpha['branch']->id)
        ->assertJsonPath('data.terminal.id', $alpha['terminal']->id);
});

it('registers octane state reset listeners and keeps tenant state out of warm singletons', function () {
    $listeners = config('octane.listeners');

    expect($listeners[RequestReceived::class])->toContain(
        CreateConfigurationSandbox::class,
        FlushLocaleState::class,
        FlushSessionState::class,
        FlushAuthenticationState::class,
        GiveNewRequestInstanceToApplication::class,
    )->and($listeners[OperationTerminated::class])
        ->toContain(FlushOnce::class, FlushTemporaryContainerInstances::class)
        ->and(config('octane.warm'))->toBe(Octane::defaultServicesToWarm())
        ->and(config('octane.warm'))->not->toContain(CompanyScopeResolver::class)
        ->and(config('octane.warm'))->not->toContain(BranchScopeResolver::class);

    expect(app(CompanyScopeResolver::class))->not->toBe(app(CompanyScopeResolver::class))
        ->and(app(BranchScopeResolver::class))->not->toBe(app(BranchScopeResolver::class));

    foreach ([CompanyScopeResolver::class, BranchScopeResolver::class] as $resolver) {
        expect((new ReflectionClass($resolver))->getProperties(ReflectionProperty::IS_STATIC))->toBe([]);
    }
});

it('keeps shared backends and forwarded headers ready for multiple octane nodes', function () {
    $env = (string) file_get_contents(base_path('.env.example'));

    expect($env)->toContain('SESSION_DRIVER=database')
        ->toContain('CACHE_STORE=database')
        ->toContain('QUEUE_CONNECTION=database')
        ->toContain('REDIS_CLIENT=phpredis')
        ->toContain('REDIS_HOST=valkey')
        ->toContain('TRUSTED_PROXIES')
        ->and(array_key_exists('trusted_proxies', config('app')))->toBeTrue()
        ->and(config('cache.stores.redis.driver'))->toBe('redis')
        ->and(config('database.redis.default.host'))->toBeString()
        ->and(config('database.redis.default.port'))->not->toBeNull();

    $property = new ReflectionProperty(TrustProxies::class, 'alwaysTrustProxies');
    $previousAlwaysTrust = $property->getValue();
    $previousConfig = config('app.trusted_proxies');

    $trustedRequest = Request::create('http://erp.example.test/api/me', 'GET', server: [
        'REMOTE_ADDR' => '10.0.0.10',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'erp.example.test',
    ]);
    $untrustedRequest = Request::create('http://erp.example.test/api/me', 'GET', server: [
        'REMOTE_ADDR' => '10.0.0.99',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'erp.example.test',
    ]);

    $trusted = [];
    $untrusted = [];

    try {
        config(['app.trusted_proxies' => '10.0.0.10']);

        (new AppServiceProvider(app()))->boot();

        (new TrustProxies)->handle($trustedRequest, function (Request $request) use (&$trusted) {
            $trusted = ['ip' => $request->ip(), 'secure' => $request->isSecure()];

            return response()->json($trusted);
        });

        (new TrustProxies)->handle($untrustedRequest, function (Request $request) use (&$untrusted) {
            $untrusted = ['ip' => $request->ip(), 'secure' => $request->isSecure()];

            return response()->json($untrusted);
        });
    } finally {
        $property->setValue(null, $previousAlwaysTrust);
        config(['app.trusted_proxies' => $previousConfig]);
        Request::setTrustedProxies([], 0);
    }

    expect($trusted)->toBe(['ip' => '203.0.113.7', 'secure' => true])
        ->and($untrusted)->toBe(['ip' => '10.0.0.99', 'secure' => false]);
});
