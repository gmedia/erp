<?php

use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class)->group('auth');

/**
 * Real Bearer tokens instead of Sanctum::actingAs(): the point is that the SPA's auth mode works.
 */
beforeEach(function () {
    $this->user = User::factory()->create();
    $this->withToken($this->user->createToken('spa')->plainTextToken);
});

function startSetup(): TestResponse
{
    return test()->postJson('/api/two-factor', ['current_password' => 'password']);
}

function enableTwoFactor(User $user): void
{
    $user->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['aaaaaaaaaa-1111111111'])),
        'two_factor_confirmed_at' => now(),
    ])->save();
}

test('setup then confirm turns two factor on and the next login is challenged', function () {
    $setup = startSetup()->assertOk()->assertJsonStructure(['qr_code_svg', 'secret_key']);

    expect($setup->json('qr_code_svg'))->toStartWith('<svg')
        ->and($setup->headers->get('Cache-Control'))->toContain('no-store')
        ->and($this->user->fresh()->hasConfirmedTwoFactor())->toBeFalse();

    $code = app(Google2FA::class)->getCurrentOtp($setup->json('secret_key'));
    $codes = $this->postJson('/api/two-factor/confirm', ['code' => $code])->assertOk()->json('recovery_codes');

    expect($codes)->toHaveCount(8)
        ->and($codes)->toBe($this->user->fresh()->recoveryCodes())
        ->and($this->user->fresh()->hasConfirmedTwoFactor())->toBeTrue()
        ->and(SecurityLog::query()->where('event', SecurityLog::EVENT_TWO_FACTOR_ENABLED)->value('user_id'))
        ->toBe($this->user->id);

    $this->postJson('/api/login', ['email' => $this->user->email, 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('requires_two_factor', true)
        ->assertJsonMissingPath('token');
});

test('a wrong code leaves two factor off', function () {
    startSetup()->assertOk();

    $this->postJson('/api/two-factor/confirm', ['code' => '000000'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('code');

    expect($this->user->fresh()->hasConfirmedTwoFactor())->toBeFalse();
});

test('confirming without a started setup is rejected', function () {
    $this->postJson('/api/two-factor/confirm', ['code' => '123456'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'two_factor.setup_not_started');
});

test('an active setup cannot be replaced', function () {
    enableTwoFactor($this->user);
    $secret = $this->user->fresh()->two_factor_secret;

    startSetup()->assertStatus(409)->assertJsonPath('error_code', 'two_factor.already_enabled');
    $this->postJson('/api/two-factor/confirm', ['code' => '123456'])->assertStatus(409);

    expect($this->user->fresh()->two_factor_secret)->toBe($secret);
});

test('turning two factor off clears everything, so a new setup starts unconfirmed', function () {
    enableTwoFactor($this->user);

    $this->deleteJson('/api/two-factor', ['current_password' => 'password'])->assertOk();

    $user = $this->user->fresh();
    expect($user->two_factor_secret)->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull()
        ->and($user->two_factor_confirmed_at)->toBeNull()
        ->and(SecurityLog::query()->where('event', SecurityLog::EVENT_TWO_FACTOR_DISABLED)->count())->toBe(1);

    startSetup()->assertOk();
    expect($this->user->fresh()->hasConfirmedTwoFactor())->toBeFalse();
});

test('recovery codes can be viewed and regenerated', function () {
    enableTwoFactor($this->user);
    $password = ['current_password' => 'password'];

    $this->postJson('/api/two-factor/recovery-codes', $password)
        ->assertOk()
        ->assertExactJson(['recovery_codes' => ['aaaaaaaaaa-1111111111']]);

    $new = $this->putJson('/api/two-factor/recovery-codes', $password)->assertOk()->json('recovery_codes');

    expect($new)->toHaveCount(8)->not->toContain('aaaaaaaaaa-1111111111')
        ->and($this->user->fresh()->recoveryCodes())->toBe($new);
});

test('recovery codes need active two factor', function () {
    $this->postJson('/api/two-factor/recovery-codes', ['current_password' => 'password'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'two_factor.not_enabled');
});

test('protected actions reject a wrong password and change nothing', function (string $method, string $uri, bool $enabled) {
    if ($enabled) {
        enableTwoFactor($this->user);
    }
    $before = $this->user->fresh()->getAttributes();

    $this->json($method, $uri, ['current_password' => 'wrong'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('current_password');

    expect($this->user->fresh()->getAttributes())->toBe($before);
})->with([
    'start setup' => ['POST', '/api/two-factor', false],
    'turn off' => ['DELETE', '/api/two-factor', true],
    'view recovery codes' => ['POST', '/api/two-factor/recovery-codes', true],
    'regenerate recovery codes' => ['PUT', '/api/two-factor/recovery-codes', true],
]);

test('an account without a password is told to set one first', function () {
    $this->user->forceFill(['password' => null])->save();

    startSetup()->assertStatus(422)->assertJsonPath('error_code', 'two_factor.password_required');
});

test('the endpoints need a token', function () {
    $this->withToken('invalid')->postJson('/api/two-factor', ['current_password' => 'password'])->assertStatus(401);
});

test('me exposes only the two factor flag', function () {
    $this->getJson('/api/me')->assertOk()->assertJsonPath('user.two_factor_enabled', false);

    // Started but unconfirmed is still off.
    startSetup()->assertOk();
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/me')->assertOk()->assertJsonPath('user.two_factor_enabled', false);

    enableTwoFactor($this->user->fresh());
    $this->app['auth']->forgetGuards();
    $response = $this->getJson('/api/me')->assertOk()->assertJsonPath('user.two_factor_enabled', true);

    expect($response->json('user'))
        ->not->toHaveKeys(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'])
        ->and($response->getContent())->not->toContain('aaaaaaaaaa-1111111111')
        ->not->toContain('JBSWY3DPEHPK3PXP');
});
