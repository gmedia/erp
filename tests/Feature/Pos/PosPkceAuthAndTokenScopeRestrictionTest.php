<?php

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Middleware\EnsurePosTerminalContext;
use App\Http\Middleware\RejectRestrictedTokenOnGeneralApi;
use App\Models\Account;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\PosAuthSession;
use App\Models\PosTerminal;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('pos');

const POS_MOBILE_REDIRECT = 'posclient://auth/callback';
const POS_LOOPBACK_REDIRECT = 'http://127.0.0.1:54321/auth/callback';

/**
 * @param  list<string>  $permissions
 */
function posCashier(Branch $branch, array $permissions = ['pos.operate']): User
{
    $user = createTestUserWithPermissions($permissions);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'department_id' => null,
        'position_id' => null,
    ]);

    return $user->fresh();
}

/**
 * @return array{company: Company, branch: Branch, terminal: PosTerminal, user: User}
 */
function pkceWorld(): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $account = Account::factory()->create(['coa_version_id' => CoaVersion::factory()->create()->id]);
    $terminal = PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'code' => 'KSR-01',
        'name' => 'Kasir Depan',
        'cash_drawer_account_id' => $account->id,
    ]);

    return ['company' => $company, 'branch' => $branch, 'terminal' => $terminal, 'user' => posCashier($branch)];
}

/**
 * @return array{verifier: string, challenge: string, state: string}
 */
function pkcePair(): array
{
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');

    return [
        'verifier' => $verifier,
        'challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'state' => bin2hex(random_bytes(12)),
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pkceSessionPayload(array $pkce, string $redirect = POS_MOBILE_REDIRECT, array $overrides = []): array
{
    return [
        'code_challenge' => $pkce['challenge'],
        'code_challenge_method' => 'S256',
        'state' => $pkce['state'],
        'redirect_uri' => $redirect,
        ...$overrides,
    ];
}

/**
 * Jalankan session + authorize + exchange; kembalikan respons exchange beserta bahan uji.
 *
 * @param  array<string, mixed>  $world
 * @return array{token: string, auth_id: string, pkce: array<string, string>, code: string}
 */
function pkceFullFlow(array $world, string $redirect = POS_MOBILE_REDIRECT): array
{
    $pkce = pkcePair();
    $authId = postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce, $redirect))->assertCreated()->json('auth_id');

    $redirectTo = postJson('/api/pos/v1/auth/authorize', [
        'auth_id' => $authId,
        'state' => $pkce['state'],
        'email' => $world['user']->email,
        'password' => 'password',
        'terminal_ulid' => $world['terminal']->ulid,
    ])->assertOk()->json('redirect_to');

    parse_str((string) parse_url($redirectTo, PHP_URL_QUERY), $query);

    $response = postJson('/api/pos/v1/auth/exchange', [
        'auth_id' => $authId,
        'code' => $query['code'],
        'code_verifier' => $pkce['verifier'],
    ])->assertOk();

    return ['token' => $response->json('access_token'), 'auth_id' => $authId, 'pkce' => $pkce, 'code' => $query['code']];
}

/**
 * @return array<string, string>
 */
function posBearer(string $token): array
{
    return ['Authorization' => 'Bearer ' . $token];
}

describe('PKCE session', function () {
    test('mendaftarkan sesi untuk redirect mobile dan loopback RFC 8252', function () {
        foreach ([POS_MOBILE_REDIRECT, POS_LOOPBACK_REDIRECT] as $redirect) {
            $pkce = pkcePair();

            $response = postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce, $redirect))->assertCreated();

            expect($response->json('state'))->toBe($pkce['state'])
                ->and($response->json('authorize_url'))->toContain('pos_auth_id=' . $response->json('auth_id'))->toContain('pos_confirm=1');
            $this->assertDatabaseHas('pos_auth_sessions', ['auth_id' => $response->json('auth_id'), 'redirect_uri' => $redirect, 'code_challenge_method' => 'S256']);
        }
    });

    test('menolak method plain, redirect jahat, dan challenge/state tidak valid', function () {
        $pkce = pkcePair();

        postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce, POS_MOBILE_REDIRECT, ['code_challenge_method' => 'plain']))
            ->assertStatus(422)->assertJsonValidationErrors('code_challenge_method');

        foreach ([
            'https://evil.example/cb',
            'http://localhost:8080/auth/callback',
            'http://127.0.0.1:80/auth/callback',
            'http://127.0.0.1:1023/auth/callback',
            'http://127.0.0.1:65536/auth/callback',
            'http://127.0.0.1:54321/auth/callback?x=1',
            'http://127.0.0.1:54321/auth/callback#frag',
            'https://127.0.0.1:54321/auth/callback',
            'posclient://auth/callback?x=1',
            'posclient://evil/callback',
        ] as $redirect) {
            postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce, $redirect))
                ->assertStatus(422)->assertJsonValidationErrors('redirect_uri');
        }

        postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce, POS_MOBILE_REDIRECT, ['code_challenge' => 'pendek']))
            ->assertStatus(422)->assertJsonValidationErrors('code_challenge');
        postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce, POS_MOBILE_REDIRECT, ['state' => 'abc']))
            ->assertStatus(422)->assertJsonValidationErrors('state');
        postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce, POS_MOBILE_REDIRECT, ['code_challenge' => ['x']]))
            ->assertStatus(422);
        expect(PosAuthSession::query()->count())->toBe(0);
    });
});

describe('authorize & exchange', function () {
    test('siklus penuh S256 menerbitkan token terbatas terikat terminal (mobile dan loopback)', function () {
        foreach ([POS_MOBILE_REDIRECT, POS_LOOPBACK_REDIRECT] as $redirect) {
            $world = pkceWorld();
            $pkce = pkcePair();
            $authId = postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce, $redirect))->json('auth_id');

            $redirectTo = postJson('/api/pos/v1/auth/authorize', [
                'auth_id' => $authId,
                'state' => $pkce['state'],
                'email' => $world['user']->email,
                'password' => 'password',
                'company_id' => $world['company']->id,
                'terminal_code' => 'KSR-01',
            ])->assertOk()->json('redirect_to');

            expect($redirectTo)->toStartWith($redirect . '?code=')->toContain('state=' . $pkce['state']);
            parse_str((string) parse_url($redirectTo, PHP_URL_QUERY), $query);

            $stored = PosAuthSession::query()->where('auth_id', $authId)->firstOrFail();
            expect($stored->code_hash)->toBe(hash('sha256', $query['code']))->and($stored->code_hash)->not->toBe($query['code']);

            $exchange = postJson('/api/pos/v1/auth/exchange', ['auth_id' => $authId, 'code' => $query['code'], 'code_verifier' => $pkce['verifier']])
                ->assertOk()
                ->assertJsonPath('token_type', 'Bearer')
                ->assertJsonPath('abilities', ['pos:operate'])
                ->assertJsonPath('terminal.ulid', $world['terminal']->ulid)
                ->assertJsonPath('terminal.code', 'KSR-01');

            $record = PersonalAccessToken::findToken($exchange->json('access_token'));
            expect($record->getAttribute('pos_terminal_id'))->toBe($world['terminal']->id)
                ->and($record->abilities)->toBe(['pos:operate'])
                ->and($stored->fresh()->claimed_at)->not->toBeNull();
        }
    });

    test('verifier salah ditolak 401 dan replay exchange kedua ditolak 401', function () {
        $world = pkceWorld();
        $pkce = pkcePair();
        $authId = postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce))->json('auth_id');
        $redirectTo = postJson('/api/pos/v1/auth/authorize', ['auth_id' => $authId, 'state' => $pkce['state'], 'email' => $world['user']->email, 'password' => 'password', 'terminal_ulid' => $world['terminal']->ulid])->json('redirect_to');
        parse_str((string) parse_url($redirectTo, PHP_URL_QUERY), $query);

        postJson('/api/pos/v1/auth/exchange', ['auth_id' => $authId, 'code' => $query['code'], 'code_verifier' => str_repeat('a', 50)])
            ->assertStatus(401)->assertJsonPath('error_code', 'pos.pkce_invalid');

        // Percobaan gagal menghanguskan sesi: verifier benar sesudahnya tetap ditolak.
        postJson('/api/pos/v1/auth/exchange', ['auth_id' => $authId, 'code' => $query['code'], 'code_verifier' => $pkce['verifier']])
            ->assertStatus(401)->assertJsonPath('error_code', 'pos.pkce_invalid');
        expect(DB::table('personal_access_tokens')->count())->toBe(0);
    });

    test('replay exchange sukses kedua kali ditolak 401 dan menerbitkan satu token saja', function () {
        $world = pkceWorld();
        $flow = pkceFullFlow($world);

        postJson('/api/pos/v1/auth/exchange', ['auth_id' => $flow['auth_id'], 'code' => $flow['code'], 'code_verifier' => $flow['pkce']['verifier']])
            ->assertStatus(401)->assertJsonPath('error_code', 'pos.pkce_invalid');
        expect(DB::table('personal_access_tokens')->whereNotNull('pos_terminal_id')->count())->toBe(1);
    });

    test('kode kedaluwarsa dan kode salah ditolak', function () {
        $world = pkceWorld();
        $pkce = pkcePair();
        $authId = postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce))->json('auth_id');
        $redirectTo = postJson('/api/pos/v1/auth/authorize', ['auth_id' => $authId, 'state' => $pkce['state'], 'email' => $world['user']->email, 'password' => 'password', 'terminal_ulid' => $world['terminal']->ulid])->json('redirect_to');
        parse_str((string) parse_url($redirectTo, PHP_URL_QUERY), $query);

        postJson('/api/pos/v1/auth/exchange', ['auth_id' => $authId, 'code' => 'salah', 'code_verifier' => $pkce['verifier']])->assertStatus(401);

        $second = postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce))->json('auth_id');
        postJson('/api/pos/v1/auth/authorize', ['auth_id' => $second, 'state' => $pkce['state'], 'email' => $world['user']->email, 'password' => 'password', 'terminal_ulid' => $world['terminal']->ulid])->assertOk();
        PosAuthSession::query()->where('auth_id', $second)->update(['code_expires_at' => now()->subSecond()]);
        postJson('/api/pos/v1/auth/exchange', ['auth_id' => $second, 'code' => $query['code'], 'code_verifier' => $pkce['verifier']])->assertStatus(401);
    });

    test('authorize wajib password valid walau sesi web aktif dan tidak pernah menerbitkan kode tanpanya', function () {
        $world = pkceWorld();
        $pkce = pkcePair();
        $authId = postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce))->json('auth_id');
        Sanctum::actingAs($world['user'], ['*']);

        postJson('/api/pos/v1/auth/authorize', ['auth_id' => $authId, 'state' => $pkce['state'], 'terminal_ulid' => $world['terminal']->ulid])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        postJson('/api/pos/v1/auth/authorize', ['auth_id' => $authId, 'state' => $pkce['state'], 'password' => 'salah', 'terminal_ulid' => $world['terminal']->ulid])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        expect(PosAuthSession::query()->where('auth_id', $authId)->value('code_hash'))->toBeNull();

        postJson('/api/pos/v1/auth/authorize', ['auth_id' => $authId, 'state' => $pkce['state'], 'password' => 'password', 'terminal_ulid' => $world['terminal']->ulid])
            ->assertOk();
    });

    test('authorize menolak state salah, sesi dipakai ulang, user tanpa izin, dan terminal nonaktif', function () {
        $world = pkceWorld();
        $pkce = pkcePair();
        $authId = postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce))->json('auth_id');
        $base = ['auth_id' => $authId, 'email' => $world['user']->email, 'password' => 'password', 'terminal_ulid' => $world['terminal']->ulid];

        postJson('/api/pos/v1/auth/authorize', [...$base, 'state' => 'state-yang-salah-123'])->assertStatus(401);

        $noPermission = posCashier($world['branch'], []);
        postJson('/api/pos/v1/auth/authorize', [...$base, 'email' => $noPermission->email, 'state' => $pkce['state']])
            ->assertStatus(403)->assertJsonPath('error_code', 'pos.terminal_access_denied');

        $world['terminal']->update(['is_active' => false]);
        postJson('/api/pos/v1/auth/authorize', [...$base, 'state' => $pkce['state']])
            ->assertStatus(403)->assertJsonPath('error_code', 'pos.terminal_inactive');
        $world['terminal']->update(['is_active' => true]);

        postJson('/api/pos/v1/auth/authorize', [...$base, 'state' => $pkce['state']])->assertOk();
        postJson('/api/pos/v1/auth/authorize', [...$base, 'state' => $pkce['state']])->assertStatus(401);
    });

    test('authorize menolak sesi tidak sah sebelum memeriksa kredensial (anti-enumerasi)', function () {
        $world = pkceWorld();
        $pkce = pkcePair();

        // auth_id tidak dikenal + password salah: harus 401 sesi PKCE, bukan 422 kredensial.
        postJson('/api/pos/v1/auth/authorize', [
            'auth_id' => (string) str()->uuid(),
            'state' => $pkce['state'],
            'email' => $world['user']->email,
            'password' => 'salah',
            'terminal_ulid' => $world['terminal']->ulid,
        ])->assertStatus(401)->assertJsonPath('error_code', 'pos.pkce_invalid');

        $authId = postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce))->json('auth_id');
        PosAuthSession::query()->where('auth_id', $authId)->update(['claimed_at' => now()]);

        postJson('/api/pos/v1/auth/authorize', [
            'auth_id' => $authId,
            'state' => $pkce['state'],
            'email' => $world['user']->email,
            'password' => 'password',
            'terminal_ulid' => $world['terminal']->ulid,
        ])->assertStatus(401)->assertJsonPath('error_code', 'pos.pkce_invalid');

        expect(PosAuthSession::query()->where('auth_id', $authId)->value('code_hash'))->toBeNull();
    });

    test('exchange dan logout mencatat SecurityLog dengan kanal pos', function () {
        $world = pkceWorld();
        $flow = pkceFullFlow($world);

        $login = SecurityLog::query()->where('event', SecurityLog::EVENT_LOGIN_SUCCESS)->latest('id')->firstOrFail();
        expect($login->user_id)->toBe($world['user']->id)
            ->and($login->metadata['channel'])->toBe('pos')
            ->and($login->metadata['pos_terminal_id'])->toBe($world['terminal']->id);

        postJson('/api/pos/v1/auth/logout-cashier', [], posBearer($flow['token']))->assertOk();

        $logout = SecurityLog::query()->where('event', SecurityLog::EVENT_LOGOUT)->latest('id')->firstOrFail();
        expect($logout->user_id)->toBe($world['user']->id)
            ->and($logout->metadata['channel'])->toBe('pos')
            ->and($logout->metadata['pos_terminal_id'])->toBe($world['terminal']->id);
    });

    test('kegagalan password dan otorisasi supervisor mencatat SecurityLog login gagal', function () {
        $world = pkceWorld();
        $pkce = pkcePair();
        $authId = postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce))->json('auth_id');

        postJson('/api/pos/v1/auth/authorize', [
            'auth_id' => $authId,
            'state' => $pkce['state'],
            'email' => $world['user']->email,
            'password' => 'salah',
            'terminal_ulid' => $world['terminal']->ulid,
        ])->assertStatus(422);

        $failed = SecurityLog::query()->where('event', SecurityLog::EVENT_LOGIN_FAILED)->latest('id')->firstOrFail();
        expect($failed->metadata['channel'])->toBe('pos')
            ->and($failed->metadata['reason'])->toBe('password');

        $flow = pkceFullFlow($world);
        postJson('/api/pos/v1/auth/logout', [
            'has_unsynced_queue' => true,
            'supervisor_email' => $world['user']->email,
            'supervisor_password' => 'password',
        ], posBearer($flow['token']))->assertStatus(403);

        $supervisorFailure = SecurityLog::query()->where('event', SecurityLog::EVENT_LOGIN_FAILED)->latest('id')->firstOrFail();
        expect($supervisorFailure->metadata['reason'])->toBe('supervisor_authorization')
            ->and($supervisorFailure->metadata['pos_terminal_id'])->toBe($world['terminal']->id);
    });

    test('GET /login dengan pos_auth_id tidak pernah mengalihkan ke posclient atau loopback', function () {
        $world = pkceWorld();
        Sanctum::actingAs($world['user'], ['*']);

        $response = $this->get('/login?pos_auth_id=' . (string) str()->uuid() . '&state=abcdefghijklmnop&pos_confirm=1');

        $response->assertOk();
        expect($response->headers->get('Location'))->toBeNull();
    });
});

describe('isolasi token terbatas', function () {
    test('token POS ditolak 403 di API umum dan unggah non pos_payment_proof', function () {
        $world = pkceWorld();
        $flow = pkceFullFlow($world);

        foreach (['/api/users', '/api/journal-entries', '/api/accounts', '/api/admin-settings', '/api/me', '/api/mobile-app'] as $path) {
            getJson($path, posBearer($flow['token']))->assertStatus(403)->assertJsonPath('error_code', 'pos.token_scope_restricted');
        }

        postJson('/api/uploads', ['purpose' => 'company_logo', 'file_name' => 'logo.svg', 'file_size' => 100], posBearer($flow['token']))
            ->assertStatus(403)->assertJsonPath('error_code', 'pos.token_scope_restricted');
        postJson('/api/uploads', ['file_name' => 'logo.svg'], posBearer($flow['token']))
            ->assertStatus(403)->assertJsonPath('error_code', 'pos.token_scope_restricted');
    });

    test('token POS boleh unggah pos_payment_proof miliknya saja dan logout-cashier', function () {
        config(['uploads.purposes.pos_payment_proof' => [
            'folder' => 'pos/payment-proofs',
            'extensions' => ['jpg', 'jpeg', 'png', 'pdf'],
            'mimes' => ['image/jpeg', 'image/png', 'application/pdf'],
            'max_kb' => 5120,
        ]]);
        $world = pkceWorld();
        $flow = pkceFullFlow($world);
        $headers = posBearer($flow['token']);

        $init = postJson('/api/uploads', ['purpose' => 'pos_payment_proof', 'file_name' => 'bukti.jpg', 'file_size' => 2048], $headers)->assertCreated();
        $uploadId = $init->json('id') ?? ChunkedUpload::query()->where('user_id', $world['user']->id)->value('id');

        getJson('/api/uploads/' . $uploadId, $headers)->assertOk();

        $foreign = ChunkedUpload::factory()->create(['user_id' => $world['user']->id, 'purpose' => 'test']);
        getJson('/api/uploads/' . $foreign->id, $headers)->assertStatus(403)->assertJsonPath('error_code', 'pos.token_scope_restricted');

        $others = ChunkedUpload::factory()->create(['purpose' => 'pos_payment_proof']);
        getJson('/api/uploads/' . $others->id, $headers)->assertStatus(403);

        postJson('/api/pos/v1/auth/logout-cashier', [], $headers)->assertOk();
        expect(PersonalAccessToken::findToken($flow['token']))->toBeNull();
    });

    test('token umum penuh dan sesi SPA tidak terganggu', function () {
        $user = createTestUserWithPermissions(['user']);

        $plain = $user->createToken('mobile_app');
        expect($plain->accessToken->getAttribute('pos_terminal_id'))->toBeNull();
        getJson('/api/me', posBearer($plain->plainTextToken))->assertOk();

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user, ['*']);
        getJson('/api/me')->assertOk();
    });

    test('token ber-ability pos:operate tanpa terminal tetap dianggap terbatas', function () {
        $user = createTestUserWithPermissions(['user']);
        $token = $user->createToken('legacy', ['pos:operate']);

        getJson('/api/me', posBearer($token->plainTextToken))->assertStatus(403)->assertJsonPath('error_code', 'pos.token_scope_restricted');
    });

    test('token umum tidak dapat mengakses endpoint terminal POS', function () {
        $user = createTestUserWithPermissions(['pos.operate']);
        $token = $user->createToken('mobile_app');

        postJson('/api/pos/v1/auth/logout-cashier', [], posBearer($token->plainTextToken))
            ->assertStatus(403)->assertJsonPath('error_code', 'pos.token_scope_restricted');
    });

    test('setiap route auth:sanctum di luar api/pos/v1 memakai RejectRestrictedTokenOnGeneralApi', function () {
        $violations = [];

        foreach (Route::getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();

            if (! in_array('auth:sanctum', $middleware, true)) {
                continue;
            }

            if (str_starts_with($route->uri(), 'api/pos/v1')) {
                continue;
            }

            if (! in_array(RejectRestrictedTokenOnGeneralApi::class, $middleware, true)) {
                $violations[] = ($route->methods()[0] ?? 'GET') . ' ' . $route->uri();
            }
        }

        expect($violations)->toBe([]);
    });
});

describe('EnsurePosTerminalContext', function () {
    test('terminal nonaktif dan akses cabang dicabut ditolak 403', function () {
        $world = pkceWorld();
        $flow = pkceFullFlow($world);
        $headers = posBearer($flow['token']);

        $world['terminal']->update(['is_active' => false]);
        postJson('/api/pos/v1/auth/logout-cashier', [], $headers)->assertStatus(403)->assertJsonPath('error_code', 'pos.terminal_inactive');
        $world['terminal']->update(['is_active' => true]);

        $otherBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
        Employment::query()->where('employee_id', $world['user']->employee->id)->update(['branch_id' => $otherBranch->id]);
        $this->app['auth']->forgetGuards();
        postJson('/api/pos/v1/auth/logout-cashier', [], $headers)->assertStatus(403)->assertJsonPath('error_code', 'pos.terminal_access_denied');

        Employment::query()->where('employee_id', $world['user']->employee->id)->update(['branch_id' => $world['branch']->id]);
        $permissionId = Permission::query()->where('name', 'pos.operate')->value('id');
        $world['user']->employee->permissions()->detach($permissionId);
        $this->app['auth']->forgetGuards();
        postJson('/api/pos/v1/auth/logout-cashier', [], $headers)->assertStatus(403)->assertJsonPath('error_code', 'pos.terminal_access_denied');
    });

    test('company_id, branch_id, dan warehouse_id palsu dari klien diabaikan', function () {
        $world = pkceWorld();
        $flow = pkceFullFlow($world);
        $foreignBranch = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);

        $captured = null;
        Route::middleware(['auth:sanctum', EnsurePosTerminalContext::class])
            ->post('/api/pos/v1/__context-probe', function (Request $request) use (&$captured) {
                $captured = $request->only(['company_id', 'branch_id', 'warehouse_id']) + ['query' => $request->query('branch_id')];

                return response()->json(['ok' => true]);
            });
        app('router')->getRoutes()->refreshNameLookups();
        app('router')->getRoutes()->refreshActionLookups();

        postJson('/api/pos/v1/__context-probe?branch_id=' . $foreignBranch->id, [
            'company_id' => $foreignBranch->company_id,
            'branch_id' => $foreignBranch->id,
            'warehouse_id' => 999999,
        ], posBearer($flow['token']))->assertOk();

        expect($captured)->toBe([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'warehouse_id' => $world['terminal']->warehouse_id,
            'query' => null,
        ]);
    });

    test('kasir diterminasi, tanpa cabang, atau perusahaan nonaktif ditolak 403', function () {
        $world = pkceWorld();
        $pkce = pkcePair();
        $authId = postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce))->json('auth_id');
        $payload = [
            'auth_id' => $authId,
            'state' => $pkce['state'],
            'email' => $world['user']->email,
            'password' => 'password',
            'terminal_ulid' => $world['terminal']->ulid,
        ];
        $employeeId = $world['user']->employee->id;

        Employment::query()->where('employee_id', $employeeId)->update([
            'is_current' => false,
            'termination_date' => now()->subDay()->toDateString(),
        ]);
        postJson('/api/pos/v1/auth/authorize', $payload)
            ->assertStatus(403)->assertJsonPath('error_code', 'pos.terminal_access_denied');

        Employment::query()->where('employee_id', $employeeId)->update([
            'is_current' => true,
            'termination_date' => now()->addMonth()->toDateString(),
            'branch_id' => null,
        ]);
        postJson('/api/pos/v1/auth/authorize', $payload)
            ->assertStatus(403)->assertJsonPath('error_code', 'pos.terminal_access_denied');

        Employment::query()->where('employee_id', $employeeId)->update([
            'branch_id' => $world['branch']->id,
            'termination_date' => null,
        ]);
        $world['company']->update(['is_active' => false]);
        postJson('/api/pos/v1/auth/authorize', $payload)
            ->assertStatus(403)->assertJsonPath('error_code', 'pos.terminal_access_denied');

        expect(PosAuthSession::query()->where('auth_id', $authId)->value('code_hash'))->toBeNull();
    });

    test('supervisor diterminasi atau tanpa cabang ditolak 403', function () {
        $world = pkceWorld();
        $flow = pkceFullFlow($world);
        $headers = posBearer($flow['token']);
        $supervisor = posCashier($world['branch'], ['pos.terminal.manage']);
        $payload = [
            'has_unsynced_queue' => true,
            'supervisor_email' => $supervisor->email,
            'supervisor_password' => 'password',
        ];

        Employment::query()->where('employee_id', $supervisor->employee->id)->update([
            'is_current' => false,
            'termination_date' => now()->subDay()->toDateString(),
        ]);
        postJson('/api/pos/v1/auth/logout', $payload, $headers)
            ->assertStatus(403)->assertJsonPath('error_code', 'pos.unsynced_logout_requires_supervisor');

        Employment::query()->where('employee_id', $supervisor->employee->id)->update([
            'is_current' => true,
            'termination_date' => now()->addMonth()->toDateString(),
            'branch_id' => null,
        ]);
        postJson('/api/pos/v1/auth/logout', $payload, $headers)
            ->assertStatus(403)->assertJsonPath('error_code', 'pos.unsynced_logout_requires_supervisor');

        expect(PersonalAccessToken::findToken($flow['token']))->not->toBeNull();
    });

    test('GET dan POST memaksa company_id terminal walau klien mengirim header, query, dan body lain', function () {
        $world = pkceWorld();
        $viewer = posCashier($world['branch'], ['pos.operate', 'view_all_companies']);
        $pkce = pkcePair();
        $authId = postJson('/api/pos/v1/auth/session', pkceSessionPayload($pkce))->json('auth_id');
        $redirectTo = postJson('/api/pos/v1/auth/authorize', [
            'auth_id' => $authId,
            'state' => $pkce['state'],
            'email' => $viewer->email,
            'password' => 'password',
            'terminal_ulid' => $world['terminal']->ulid,
        ])->assertOk()->json('redirect_to');
        parse_str((string) parse_url($redirectTo, PHP_URL_QUERY), $query);
        $token = postJson('/api/pos/v1/auth/exchange', [
            'auth_id' => $authId,
            'code' => $query['code'],
            'code_verifier' => $pkce['verifier'],
        ])->assertOk()->json('access_token');

        $foreignCompany = Company::factory()->create();
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);

        $captured = null;
        Route::prefix('api/pos/v1')
            ->withoutMiddleware(ResolveCompanyContext::class)
            ->middleware(['api', 'auth:sanctum', EnsurePosTerminalContext::class])
            ->group(function () use (&$captured) {
                $probe = function (Request $request) use (&$captured) {
                    $captured = [
                        'resolved' => app(CompanyScopeResolver::class)->resolve($request),
                        'integer' => $request->integer('company_id'),
                        'branch' => $request->integer('branch_id'),
                        'warehouse' => $request->integer('warehouse_id'),
                        'header' => $request->headers->get(CompanyScopeResolver::HEADER),
                    ];

                    return response()->json(['ok' => true]);
                };

                Route::get('__scope-probe', $probe);
                Route::post('__scope-probe', $probe);
            });
        app('router')->getRoutes()->refreshNameLookups();
        app('router')->getRoutes()->refreshActionLookups();

        $headers = [...posBearer($token), 'X-Company-Id' => (string) $foreignCompany->id];

        getJson(
            '/api/pos/v1/__scope-probe?company_id=' . $foreignCompany->id . '&branch_id=' . $foreignBranch->id . '&warehouse_id=999999',
            $headers,
        )->assertOk();
        expect($captured)->toBe([
            'resolved' => $world['company']->id,
            'integer' => $world['company']->id,
            'branch' => $world['branch']->id,
            'warehouse' => $world['terminal']->warehouse_id,
            'header' => null,
        ]);

        $captured = null;
        postJson('/api/pos/v1/__scope-probe?company_id=' . $foreignCompany->id, [
            'company_id' => $foreignCompany->id,
            'branch_id' => $foreignBranch->id,
            'warehouse_id' => 999999,
        ], $headers)->assertOk();
        expect($captured)->toBe([
            'resolved' => $world['company']->id,
            'integer' => $world['company']->id,
            'branch' => $world['branch']->id,
            'warehouse' => $world['terminal']->warehouse_id,
            'header' => null,
        ]);
    });
});

describe('siklus hidup token terminal', function () {
    test('menghapus terminal ikut menghapus token terikatnya, token umum tetap', function () {
        $world = pkceWorld();
        $flow = pkceFullFlow($world);
        $plain = $world['user']->createToken('mobile_app');

        $world['terminal']->delete();

        expect(PersonalAccessToken::findToken($flow['token']))->toBeNull()
            ->and(PersonalAccessToken::findToken($plain->plainTextToken))->not->toBeNull();
    });
});

describe('logout', function () {
    test('logout tanpa antrean tertunda mencabut token', function () {
        $world = pkceWorld();
        $flow = pkceFullFlow($world);

        postJson('/api/pos/v1/auth/logout', ['has_unsynced_queue' => false], posBearer($flow['token']))->assertOk();
        expect(PersonalAccessToken::findToken($flow['token']))->toBeNull();
    });

    test('logout dengan antrean belum tersinkron wajib supervisor berbeda yang berizin', function () {
        $world = pkceWorld();
        $flow = pkceFullFlow($world);
        $headers = posBearer($flow['token']);
        $supervisor = posCashier($world['branch'], ['pos.terminal.manage']);
        $plainCashier = posCashier($world['branch'], ['pos.operate']);
        $payload = ['has_unsynced_queue' => true];

        postJson('/api/pos/v1/auth/logout', $payload, $headers)->assertStatus(403)->assertJsonPath('error_code', 'pos.unsynced_logout_requires_supervisor');
        postJson('/api/pos/v1/auth/logout', [...$payload, 'supervisor_email' => $world['user']->email, 'supervisor_password' => 'password'], $headers)
            ->assertStatus(403)->assertJsonPath('error_code', 'pos.unsynced_logout_requires_supervisor');
        postJson('/api/pos/v1/auth/logout', [...$payload, 'supervisor_email' => $plainCashier->email, 'supervisor_password' => 'password'], $headers)
            ->assertStatus(403);
        postJson('/api/pos/v1/auth/logout', [...$payload, 'supervisor_email' => $supervisor->email, 'supervisor_password' => 'salah'], $headers)
            ->assertStatus(403);
        expect(PersonalAccessToken::findToken($flow['token']))->not->toBeNull();

        postJson('/api/pos/v1/auth/logout', [...$payload, 'supervisor_email' => $supervisor->email, 'supervisor_password' => 'password'], $headers)->assertOk();
        expect(PersonalAccessToken::findToken($flow['token']))->toBeNull();
    });

    test('supervisor dari cabang lain ditolak', function () {
        $world = pkceWorld();
        $flow = pkceFullFlow($world);
        $otherBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
        $supervisor = posCashier($otherBranch, ['pos.terminal.manage']);

        postJson('/api/pos/v1/auth/logout', ['has_unsynced_queue' => true, 'supervisor_email' => $supervisor->email, 'supervisor_password' => 'password'], posBearer($flow['token']))
            ->assertStatus(403)->assertJsonPath('error_code', 'pos.unsynced_logout_requires_supervisor');
    });
});
