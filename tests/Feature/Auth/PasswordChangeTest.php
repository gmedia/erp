<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class)->group('auth');

/**
 * Real Bearer tokens instead of Sanctum::actingAs(): the point is that a token alone isn't enough.
 */
beforeEach(function () {
    $this->user = User::factory()->create();
    $this->withToken($this->user->createToken('spa')->plainTextToken);
});

/**
 * @return array{password: string, password_confirmation: string}
 */
function newPasswordPayload(): array
{
    return ['password' => 'kata-sandi-baru', 'password_confirmation' => 'kata-sandi-baru'];
}

// Both endpoints share one request and one action, so every rule is checked on both.
dataset('password endpoints', [
    'settings page' => ['PUT', '/api/password'],
    'social accounts' => ['POST', '/api/social/set-password'],
]);

test('the current password is required when the account has one', function (string $method, string $uri) {
    $this->json($method, $uri, newPasswordPayload())
        ->assertStatus(422)
        ->assertJsonValidationErrors('current_password')
        ->assertJsonMissingValidationErrors('password');

    expect(Hash::check('password', $this->user->fresh()->password))->toBeTrue();
})->with('password endpoints');

test('a wrong current password changes nothing', function (string $method, string $uri, mixed $currentPassword) {
    $this->json($method, $uri, ['current_password' => $currentPassword, ...newPasswordPayload()])
        ->assertStatus(422)
        ->assertJsonValidationErrors('current_password');

    expect(Hash::check('password', $this->user->fresh()->password))->toBeTrue();
})->with('password endpoints')->with([
    'wrong' => ['salah'],
    'empty' => [''],
    'not a string' => [['password']],
]);

test('the correct current password changes the password', function (string $method, string $uri) {
    $this->json($method, $uri, ['current_password' => 'password', ...newPasswordPayload()])
        ->assertOk()
        ->assertExactJson(['message' => __('social_auth_api.password_set')]);

    expect(Hash::check('kata-sandi-baru', $this->user->fresh()->password))->toBeTrue();

    $this->postJson('/api/login', ['email' => $this->user->email, 'password' => 'kata-sandi-baru'])->assertOk();
    $this->postJson('/api/login', ['email' => $this->user->email, 'password' => 'password'])->assertStatus(422);
})->with('password endpoints');

test('an account without a password sets its first one, then needs it', function (string $method, string $uri) {
    $this->user->forceFill(['password' => null])->save();

    $this->json($method, $uri, newPasswordPayload())->assertOk();
    expect(Hash::check('kata-sandi-baru', $this->user->fresh()->password))->toBeTrue();

    $this->app['auth']->forgetGuards();
    $this->json($method, $uri, ['password' => 'diambil-alih', 'password_confirmation' => 'diambil-alih'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('current_password');
    expect(Hash::check('kata-sandi-baru', $this->user->fresh()->password))->toBeTrue();
})->with('password endpoints');

test('the new password must be confirmed and long enough', function (string $method, string $uri, array $payload) {
    $this->json($method, $uri, ['current_password' => 'password', ...$payload])
        ->assertStatus(422)
        ->assertJsonValidationErrors('password')
        ->assertJsonMissingValidationErrors('current_password');

    expect(Hash::check('password', $this->user->fresh()->password))->toBeTrue();
})->with('password endpoints')->with([
    'mismatch' => [['password' => 'kata-sandi-baru', 'password_confirmation' => 'kata-sandi-lain']],
    'no confirmation' => [['password' => 'kata-sandi-baru']],
    'too short' => [['password' => 'pendek', 'password_confirmation' => 'pendek']],
]);

test('the endpoints need a token', function (string $method, string $uri) {
    $this->withToken('invalid')
        ->json($method, $uri, ['current_password' => 'password', ...newPasswordPayload()])
        ->assertStatus(401);
})->with('password endpoints');

test('guessing the current password is throttled across both endpoints', function () {
    $guess = ['current_password' => 'salah', ...newPasswordPayload()];

    foreach (range(1, 5) as $ignored) {
        $this->putJson('/api/password', $guess)->assertStatus(422);
        $this->postJson('/api/social/set-password', $guess)->assertStatus(422);
    }

    // The right password no longer helps either, on whichever endpoint it is tried.
    $correct = ['current_password' => 'password', ...newPasswordPayload()];
    $this->putJson('/api/password', $correct)->assertStatus(429);
    $this->postJson('/api/social/set-password', $correct)->assertStatus(429);

    expect(Hash::check('password', $this->user->fresh()->password))->toBeTrue();
});

test('me tells whether a password is set and never exposes the hash', function () {
    $response = $this->getJson('/api/me')->assertOk()->assertJsonPath('user.has_password', true);

    expect($response->json('user'))->not->toHaveKey('password')
        ->and($response->getContent())->not->toContain(trim(json_encode($this->user->password), '"'));

    $this->user->forceFill(['password' => null])->save();
    $this->app['auth']->forgetGuards();

    $this->getJson('/api/me')->assertOk()->assertJsonPath('user.has_password', false);
});
