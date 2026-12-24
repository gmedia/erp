<?php

use App\Actions\SocialAuth\CreateSocialLoginTicketAction;
use App\Models\SocialLoginTicket;
use App\Models\User;
use App\Services\SocialAuth\OAuthStateManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Sanctum\PersonalAccessToken;
use Mockery as M;

uses(RefreshDatabase::class)->group('social-auth');

afterEach(function () {
    M::close();
});

function twoFactorUser(): User
{
    return User::factory()->create([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_confirmed_at' => now(),
    ]);
}

test('two factor verify rejects invalid ticket', function () {
    $response = $this->postJson('/api/social/two-factor/verify', [
        'social_ticket' => 'bogus',
        'code' => '123456',
    ]);

    $response->assertStatus(401)->assertJson(['error_code' => 'ticket_invalid']);
});

test('two factor verify rejects wrong code and consumes ticket', function () {
    $user = twoFactorUser();
    $ticket = app(CreateSocialLoginTicketAction::class)->execute(
        $user, request(), 'nonce-2fa', 'google', 'workspace'
    );

    app()->instance(TwoFactorAuthenticationProvider::class, M::mock(TwoFactorAuthenticationProvider::class)
        ->shouldReceive('verify')->andReturn(false)->getMock());

    $response = $this->postJson('/api/social/two-factor/verify', [
        'social_ticket' => $ticket,
        'code' => '000000',
    ]);

    $response->assertStatus(422)->assertJson(['error_code' => 'invalid_two_factor_code']);
    expect(SocialLoginTicket::query()->whereNull('consumed_at')->count())->toBe(0);
});

test('two factor verify issues fresh ticket on valid code', function () {
    $user = twoFactorUser();
    $ticket = app(CreateSocialLoginTicketAction::class)->execute(
        $user, request(), 'nonce-2fa-ok', 'google', 'workspace'
    );

    app()->instance(TwoFactorAuthenticationProvider::class, M::mock(TwoFactorAuthenticationProvider::class)
        ->shouldReceive('verify')->andReturn(true)->getMock());

    $response = $this->postJson('/api/social/two-factor/verify', [
        'social_ticket' => $ticket,
        'code' => '123456',
    ]);

    $response->assertOk()->assertJsonStructure(['ticket']);
    expect(SocialLoginTicket::query()->whereNull('consumed_at')->count())->toBe(1);
});

test('the challenge ticket cannot be exchanged for a token without a code', function () {
    $ticket = app(CreateSocialLoginTicketAction::class)->execute(
        twoFactorUser(), request(), 'nonce-2fa-bypass', 'google', 'workspace'
    );

    $this->postJson('/api/social/exchange', [], ['X-Social-Ticket-Token' => $ticket])
        ->assertStatus(403)
        ->assertJson(['error_code' => 'two_factor_required']);

    expect(PersonalAccessToken::query()->count())->toBe(0);
});

test('the ticket issued after a valid code is exchanged for a token', function () {
    $user = twoFactorUser();
    $ticket = app(CreateSocialLoginTicketAction::class)->execute(
        $user, request(), 'nonce-2fa-full', 'google', 'workspace'
    );

    app()->instance(TwoFactorAuthenticationProvider::class, M::mock(TwoFactorAuthenticationProvider::class)
        ->shouldReceive('verify')->andReturn(true)->getMock());

    $verified = $this->postJson('/api/social/two-factor/verify', [
        'social_ticket' => $ticket,
        'code' => '123456',
    ])->assertOk()->json('ticket');

    $this->postJson('/api/social/exchange', [], ['X-Social-Ticket-Token' => $verified])
        ->assertOk()
        ->assertJsonStructure(['token', 'user']);

    expect($user->tokens()->count())->toBe(1);
});

test('social login accepts a recovery code once', function () {
    $user = twoFactorUser();
    $user->forceFill([
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['code-one', 'code-two'])),
    ])->save();

    $verify = fn (string $nonce) => $this->postJson('/api/social/two-factor/verify', [
        'social_ticket' => app(CreateSocialLoginTicketAction::class)->execute(
            $user, request(), $nonce, 'google', 'workspace'
        ),
        'recovery_code' => 'code-one',
    ]);

    $verify('nonce-recovery-1')->assertOk()->assertJsonStructure(['ticket']);
    $verify('nonce-recovery-2')->assertStatus(422)->assertJson(['error_code' => 'invalid_two_factor_code']);

    expect($user->fresh()->recoveryCodes())->toBe(['code-two']);
});

test('oauth state manager exposes verifier for nonce', function () {
    $manager = app(OAuthStateManager::class);
    $state = $manager->create('google', 'login');

    expect($manager->verifierForNonce($state['nonce']))
        ->toBeString()
        ->and($manager->verifierForNonce('unknown'))->toBeNull();
});
