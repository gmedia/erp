<?php

use App\Models\SecurityLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\SocialAuth\SocialLoginPolicy;
use App\Services\TwoFactor\LoginTwoFactorChallenge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Fortify;
use Laravel\Sanctum\PersonalAccessToken;
use PragmaRX\Google2FA\Google2FA;

use function Pest\Laravel\postJson;
use function Pest\Laravel\travel;

uses(RefreshDatabase::class)->group('auth');

const LOGIN_2FA_SECRET = 'JBSWY3DPEHPK3PXP';
const LOGIN_2FA_RECOVERY_CODES = ['aaaaaaaaaa-1111111111', 'bbbbbbbbbb-2222222222'];

function loginTwoFactorUser(array $attributes = []): User
{
    return User::factory()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt(LOGIN_2FA_SECRET),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(LOGIN_2FA_RECOVERY_CODES)),
        'two_factor_confirmed_at' => now(),
        ...$attributes,
    ]);
}

function loginWithPassword(User $user, array $extra = []): TestResponse
{
    return postJson('/api/login', ['email' => $user->email, 'password' => 'password', ...$extra]);
}

function loginTicket(User $user, array $extra = []): string
{
    return loginWithPassword($user, $extra)->assertOk()->json('two_factor_ticket');
}

function validTotp(): string
{
    return app(Google2FA::class)->getCurrentOtp(LOGIN_2FA_SECRET);
}

/** A 6-digit code outside the whole accepted window, so the test can't pass or fail by luck. */
function wrongTotp(): string
{
    $engine = app(Google2FA::class);
    $now = $engine->getTimestamp();
    $accepted = array_map(fn (int $step): string => $engine->oathTotp(LOGIN_2FA_SECRET, $now + $step), range(-3, 3));

    return collect(range(0, 99))
        ->map(fn (int $n): string => str_pad((string) $n, 6, '0', STR_PAD_LEFT))
        ->first(fn (string $code): bool => ! in_array($code, $accepted, true));
}

function verifyLogin(string $ticket, array $credential): TestResponse
{
    return postJson('/api/login/two-factor/verify', ['ticket' => $ticket, ...$credential]);
}

describe('password step', function () {
    test('a user without two factor still receives a token directly', function () {
        $user = User::factory()->create();

        loginWithPassword($user, ['device_name' => 'tablet'])
            ->assertOk()
            ->assertJsonStructure(['token', 'user'])
            ->assertJsonMissingPath('requires_two_factor');

        expect($user->tokens()->pluck('name')->all())->toBe(['tablet'])
            ->and(SecurityLog::query()->where('event', SecurityLog::EVENT_LOGIN_SUCCESS)->value('user_id'))->toBe($user->id);
    });

    test('an unconfirmed setup does not block login', function () {
        $user = loginTwoFactorUser(['two_factor_confirmed_at' => null]);

        loginWithPassword($user)->assertOk()->assertJsonStructure(['token', 'user']);
    });

    test('a confirmed user receives a ticket and no token', function () {
        $user = loginTwoFactorUser();

        $response = loginWithPassword($user)->assertOk();

        expect(array_keys($response->json()))->toEqualCanonicalizing(['requires_two_factor', 'two_factor_ticket'])
            ->and($response->json('requires_two_factor'))->toBeTrue()
            ->and($response->json('two_factor_ticket'))->toHaveLength(64)
            ->and(PersonalAccessToken::query()->count())->toBe(0);

        $this->assertGuest();
        expect(SecurityLog::query()->where('event', SecurityLog::EVENT_LOGIN_SUCCESS)->exists())->toBeFalse()
            ->and(SecurityLog::query()->where('event', SecurityLog::EVENT_LOGIN_FAILED)->exists())->toBeFalse();
    });

    test('a wrong password gives the same answer with and without two factor', function () {
        $credentials = ['password' => 'wrong-password'];

        $users = [loginTwoFactorUser(), User::factory()->create()];

        $with = loginWithPassword($users[0], $credentials)->assertStatus(422)->json();
        $without = loginWithPassword($users[1], $credentials)->assertStatus(422)->json();

        $loggedEmails = SecurityLog::query()->where('event', SecurityLog::EVENT_LOGIN_FAILED)->pluck('attempted_email');

        expect($with)->toBe($without)
            ->and($loggedEmails->unique()->values()->all())->toBe([$users[0]->email, $users[1]->email]);
    });

    test('an outdated password hash is still upgraded at login', function () {
        $user = User::factory()->create();
        $weakHash = password_hash('password', PASSWORD_BCRYPT, ['cost' => 5]);
        DB::table('users')->where('id', $user->id)->update(['password' => $weakHash]);

        loginWithPassword($user)->assertOk();

        expect($user->fresh()->password)->not->toBe($weakHash)
            ->and(Hash::check('password', $user->fresh()->password))->toBeTrue();
    });
});

describe('code step', function () {
    test('a valid code exchanges the ticket for a token exactly once', function () {
        $user = loginTwoFactorUser();
        $ticket = loginTicket($user, ['device_name' => 'tablet']);

        $response = verifyLogin($ticket, ['code' => validTotp()])
            ->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'employee']])
            ->assertJsonPath('user.id', $user->id);

        expect($user->tokens()->pluck('name')->all())->toBe(['tablet']);

        $this->withToken($response->json('token'))->getJson('/api/me')->assertOk();

        // Forget the used timestep, so only the spent ticket can be the reason for the rejection.
        Cache::forget('fortify.2fa_timestep.' . hash_hmac('sha256', LOGIN_2FA_SECRET, (string) config('app.key')));

        verifyLogin($ticket, ['code' => validTotp()])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'two_factor.ticket_invalid');

        expect($user->tokens()->count())->toBe(1);
    });

    test('a code cannot be replayed with a second ticket', function () {
        $user = loginTwoFactorUser();
        [$first, $second] = [loginTicket($user), loginTicket($user)];
        $code = validTotp();

        verifyLogin($first, ['code' => $code])->assertOk();
        verifyLogin($second, ['code' => $code])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'two_factor.code_invalid');

        expect($user->tokens()->count())->toBe(1);
    });

    test('the fifth wrong code invalidates the ticket', function () {
        $user = loginTwoFactorUser();
        $ticket = loginTicket($user);

        foreach (range(1, LoginTwoFactorChallenge::MAX_ATTEMPTS_PER_TICKET - 1) as $attempt) {
            verifyLogin($ticket, ['code' => wrongTotp()])
                ->assertStatus(422)
                ->assertJsonPath('error_code', 'two_factor.code_invalid');
        }

        verifyLogin($ticket, ['code' => wrongTotp()])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'two_factor.attempts_exceeded');

        verifyLogin($ticket, ['code' => validTotp()])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'two_factor.ticket_invalid');

        expect(PersonalAccessToken::query()->count())->toBe(0);
    });

    test('new tickets do not reset the failure limit of the account', function () {
        $user = loginTwoFactorUser();
        $key = 'login-2fa:failures:' . $user->id;

        foreach (range(1, LoginTwoFactorChallenge::MAX_FAILURES_PER_ACCOUNT) as $ignored) {
            RateLimiter::hit($key, LoginTwoFactorChallenge::ACCOUNT_LOCK_SECONDS);
        }

        verifyLogin(loginTicket($user), ['code' => validTotp()])
            ->assertStatus(429)
            ->assertJsonPath('error_code', 'two_factor.account_locked');

        expect(PersonalAccessToken::query()->count())->toBe(0);
    });

    test('an unknown ticket is rejected', function () {
        verifyLogin(str_repeat('x', 64), ['code' => '123456'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'two_factor.ticket_invalid');
    });

    test('a ticket expires after five minutes and wrong codes do not extend it', function () {
        $ticket = loginTicket(loginTwoFactorUser());

        travel(4)->minutes();
        verifyLogin($ticket, ['code' => wrongTotp()])->assertJsonPath('error_code', 'two_factor.code_invalid');

        travel(61)->seconds();
        verifyLogin($ticket, ['code' => validTotp()])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'two_factor.ticket_invalid');

        expect(PersonalAccessToken::query()->count())->toBe(0);
    });

    test('a ticket dies when the password changes or two factor is switched off', function (array $change) {
        $user = loginTwoFactorUser();
        $ticket = loginTicket($user);

        $user->forceFill($change)->save();

        verifyLogin($ticket, ['code' => validTotp()])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'two_factor.ticket_invalid');
    })->with([
        'password changed' => [['password' => 'another-password']],
        'two factor off' => [['two_factor_secret' => null, 'two_factor_confirmed_at' => null]],
    ]);

    test('the code step is closed when an administrator disables password login', function () {
        $ticket = loginTicket(loginTwoFactorUser());

        Setting::updateOrCreate(
            ['key' => 'password_login_enabled'],
            ['group' => 'authentication', 'value' => '0', 'type' => 'boolean'],
        );
        SocialLoginPolicy::forgetCache();

        verifyLogin($ticket, ['code' => validTotp()])->assertStatus(403);
        expect(PersonalAccessToken::query()->count())->toBe(0);
    });

    test('malformed input is rejected before the ticket is touched', function (array $credential) {
        $user = loginTwoFactorUser();
        $ticket = loginTicket($user);

        verifyLogin($ticket, $credential)->assertStatus(422)->assertJsonStructure(['errors']);

        verifyLogin($ticket, ['code' => validTotp()])->assertOk();
    })->with([
        'nothing' => [[]],
        'short code' => [['code' => '123']],
        'array code' => [['code' => ['123456']]],
        'both factors' => [['code' => '123456', 'recovery_code' => LOGIN_2FA_RECOVERY_CODES[0]]],
    ]);
});

describe('recovery code', function () {
    test('works once and is removed', function () {
        $user = loginTwoFactorUser();
        $used = LOGIN_2FA_RECOVERY_CODES[0];

        verifyLogin(loginTicket($user), ['recovery_code' => $used])->assertOk()->assertJsonStructure(['token']);
        expect($user->fresh()->recoveryCodes())->toBe([LOGIN_2FA_RECOVERY_CODES[1]]);

        verifyLogin(loginTicket($user), ['recovery_code' => $used])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'two_factor.code_invalid');

        expect($user->tokens()->count())->toBe(1);
    });

    test('a wrong recovery code removes nothing', function () {
        $user = loginTwoFactorUser();

        verifyLogin(loginTicket($user), ['recovery_code' => 'aaaaaaaaaa'])->assertStatus(422);

        expect($user->fresh()->recoveryCodes())->toBe(LOGIN_2FA_RECOVERY_CODES);
    });
});

describe('security log', function () {
    test('records failure and success without any secret', function () {
        $user = loginTwoFactorUser();
        $ticket = loginTicket($user);
        $wrong = wrongTotp();
        $code = validTotp();

        verifyLogin($ticket, ['code' => $wrong])->assertStatus(422);
        verifyLogin($ticket, ['recovery_code' => 'not-a-real-code'])->assertStatus(422);
        verifyLogin($ticket, ['code' => $code])->assertOk();

        $logs = SecurityLog::query()->orderBy('id')->get();

        expect($logs->pluck('event')->all())->toBe([
            SecurityLog::EVENT_LOGIN_FAILED,
            SecurityLog::EVENT_LOGIN_FAILED,
            SecurityLog::EVENT_LOGIN_SUCCESS,
        ])
            ->and($logs->pluck('user_id')->unique()->all())->toBe([$user->id])
            ->and($logs[0]->metadata)->toBe(['method' => 'two_factor', 'reason' => 'code_invalid', 'factor' => 'totp'])
            ->and($logs[2]->metadata)->toBe(['method' => 'two_factor', 'factor' => 'totp']);

        foreach ([$ticket, $wrong, $code, 'not-a-real-code', LOGIN_2FA_SECRET, ...LOGIN_2FA_RECOVERY_CODES] as $secret) {
            expect($logs->pluck('metadata')->toJson())->not->toContain($secret);
        }
    });

    test('the cache never holds the plain ticket', function () {
        $ticket = loginTicket(loginTwoFactorUser());

        expect(Cache::has('login-2fa:ticket:' . $ticket))->toBeFalse()
            ->and(Cache::has('login-2fa:ticket:' . hash('sha256', $ticket)))->toBeTrue()
            ->and(json_encode(Cache::get('login-2fa:ticket:' . hash('sha256', $ticket))))->not->toContain($ticket);
    });
});
