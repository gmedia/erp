<?php

use App\Actions\Users\ChangeOwnPasswordAction;
use App\Models\Employee;
use App\Models\SecurityLog;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('auth');

beforeEach(function () {
    Setting::firstOrCreate(
        ['key' => 'password_login_enabled'],
        ['group' => 'authentication', 'value' => '1', 'type' => 'boolean'],
    );
});

test('own password change keeps the current token, revokes other tokens and logs password_changed once', function () {
    $user = User::factory()->create(['password' => bcrypt('kata-sandi-lama')]);
    $current = $user->createToken('spa-current');
    $user->createToken('mobile');
    $user->createToken('tablet');
    $user->forceFill(['remember_token' => 'remember-token-sebelumnya-0123456789'])->save();

    $this->withToken($current->plainTextToken)
        ->putJson('/api/password', [
            'current_password' => 'kata-sandi-lama',
            'password' => 'kata-sandi-baru-123',
            'password_confirmation' => 'kata-sandi-baru-123',
        ])
        ->assertOk();

    $user->refresh();

    expect(Hash::check('kata-sandi-baru-123', $user->password))->toBeTrue()
        ->and($user->tokens()->pluck('id')->all())->toBe([$current->accessToken->id])
        ->and($user->remember_token)->not->toBe('remember-token-sebelumnya-0123456789');

    $changedLogs = SecurityLog::query()->where('event', SecurityLog::EVENT_PASSWORD_CHANGED)->get();

    expect($changedLogs)->toHaveCount(1)
        ->and($changedLogs[0]->user_id)->toBe($user->id)
        ->and($changedLogs[0]->metadata)->toBe(['source' => 'self'])
        ->and(SecurityLog::query()->where('event', SecurityLog::EVENT_PASSWORD_RESET)->count())->toBe(0);

    $encoded = $changedLogs->toJson();
    expect($encoded)
        ->not->toContain('kata-sandi-lama')
        ->not->toContain('kata-sandi-baru-123')
        ->not->toContain($user->password);

    // The surviving token still authenticates.
    $this->app['auth']->forgetGuards();
    $this->withToken($current->plainTextToken)->getJson('/api/me')->assertOk();
});

test('social set-password revokes other tokens and keeps the current one', function () {
    $user = User::factory()->create(['password' => null]);
    $current = $user->createToken('social-current');
    $user->createToken('other-device');

    $this->withToken($current->plainTextToken)
        ->postJson('/api/social/set-password', [
            'password' => 'kata-sandi-baru-123',
            'password_confirmation' => 'kata-sandi-baru-123',
        ])
        ->assertOk();

    expect($user->fresh()->tokens()->pluck('id')->all())->toBe([$current->accessToken->id])
        ->and(
            SecurityLog::query()
                ->where('event', SecurityLog::EVENT_PASSWORD_CHANGED)
                ->where('user_id', $user->id)
                ->count(),
        )->toBe(1);
});

test('password change without a current token context revokes none and still logs', function () {
    $user = User::factory()->create(['password' => bcrypt('kata-sandi-lama')]);
    $user->createToken('device-a');
    $user->createToken('device-b');

    $fresh = $user->fresh();
    expect($fresh->currentAccessToken())->toBeNull();

    app(ChangeOwnPasswordAction::class)->execute($fresh, 'kata-sandi-baru-123');

    expect(Hash::check('kata-sandi-baru-123', $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(2)
        ->and(
            SecurityLog::query()
                ->where('event', SecurityLog::EVENT_PASSWORD_CHANGED)
                ->where('user_id', $user->id)
                ->count(),
        )->toBe(1);
});

test('failed password change revokes no tokens and writes no security log', function () {
    $user = User::factory()->create(['password' => bcrypt('kata-sandi-lama')]);
    $current = $user->createToken('spa-current');
    $user->createToken('other-device');

    $this->withToken($current->plainTextToken)
        ->putJson('/api/password', [
            'current_password' => 'salah-total',
            'password' => 'kata-sandi-baru-123',
            'password_confirmation' => 'kata-sandi-baru-123',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('current_password');

    expect(Hash::check('kata-sandi-lama', $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(2)
        ->and(SecurityLog::query()->where('event', SecurityLog::EVENT_PASSWORD_CHANGED)->count())->toBe(0)
        ->and(SecurityLog::query()->where('event', SecurityLog::EVENT_PASSWORD_RESET)->count())->toBe(0);
});

test('password reset by token revokes all tokens and logs password_reset exactly once', function () {
    $user = User::factory()->create(['password' => bcrypt('kata-sandi-lama')]);
    $user->createToken('device-a');
    $user->createToken('device-b');

    $token = Password::createToken($user);

    $this->postJson('/api/reset-password', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'kata-sandi-reset-123',
        'password_confirmation' => 'kata-sandi-reset-123',
    ])->assertOk();

    $user->refresh();

    expect(Hash::check('kata-sandi-reset-123', $user->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(0);

    $resetLogs = SecurityLog::query()
        ->where('event', SecurityLog::EVENT_PASSWORD_RESET)
        ->where('user_id', $user->id)
        ->get();

    expect($resetLogs)->toHaveCount(1)
        ->and(SecurityLog::query()->where('event', SecurityLog::EVENT_PASSWORD_CHANGED)->count())->toBe(0)
        ->and($resetLogs->toJson())->not->toContain('kata-sandi-reset-123')
        ->not->toContain($user->password);
});

test('failed password reset revokes nothing and writes no log', function () {
    $user = User::factory()->create(['password' => bcrypt('kata-sandi-lama')]);
    $user->createToken('device-a');
    $user->createToken('device-b');

    $this->postJson('/api/reset-password', [
        'token' => 'token-tidak-valid',
        'email' => $user->email,
        'password' => 'kata-sandi-reset-123',
        'password_confirmation' => 'kata-sandi-reset-123',
    ])->assertStatus(422);

    expect(Hash::check('kata-sandi-lama', $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(2)
        ->and(SecurityLog::query()->where('event', SecurityLog::EVENT_PASSWORD_RESET)->count())->toBe(0)
        ->and(SecurityLog::query()->where('event', SecurityLog::EVENT_PASSWORD_CHANGED)->count())->toBe(0);
});

test('admin password change revokes all target tokens and logs password_reset with by_admin metadata', function () {
    $target = User::factory()->create(['password' => bcrypt('kata-sandi-lama')]);
    $target->createToken('target-device-1');
    $target->createToken('target-device-2');
    $employee = Employee::factory()->create(['user_id' => $target->id]);

    $admin = createTestUserWithPermissions(['user', 'user.edit']);
    $adminToken = $admin->createToken('admin-spa');

    $this->withToken($adminToken->plainTextToken)
        ->postJson("/api/employees/{$employee->id}/user", [
            'name' => $target->name,
            'email' => $target->email,
            'password' => 'kata-sandi-admin-123',
        ])
        ->assertOk();

    expect(Hash::check('kata-sandi-admin-123', $target->fresh()->password))->toBeTrue()
        ->and($target->tokens()->count())->toBe(0)
        ->and($admin->tokens()->count())->toBe(1);

    $logs = SecurityLog::query()
        ->where('event', SecurityLog::EVENT_PASSWORD_RESET)
        ->where('user_id', $target->id)
        ->get();

    expect($logs)->toHaveCount(1)
        ->and($logs[0]->metadata)->toBe(['by_admin' => true])
        ->and($logs->toJson())->not->toContain('kata-sandi-admin-123');
});

test('admin update without password revokes no tokens and logs no password reset', function () {
    $target = User::factory()->create();
    $target->createToken('target-device-1');
    $employee = Employee::factory()->create(['user_id' => $target->id]);

    $admin = createTestUserWithPermissions(['user', 'user.edit']);

    $this->withToken($admin->createToken('admin-spa')->plainTextToken)
        ->postJson("/api/employees/{$employee->id}/user", [
            'name' => 'Nama Diperbarui',
            'email' => $target->email,
        ])
        ->assertOk();

    expect($target->tokens()->count())->toBe(1)
        ->and(
            SecurityLog::query()
                ->where('event', SecurityLog::EVENT_PASSWORD_RESET)
                ->where('user_id', $target->id)
                ->count(),
        )->toBe(0);
});

test('admin creating a new user logs user_created only, not password_reset', function () {
    $employee = Employee::factory()->create(['user_id' => null]);
    $admin = createTestUserWithPermissions(['user', 'user.edit']);

    $this->withToken($admin->createToken('admin-spa')->plainTextToken)
        ->postJson("/api/employees/{$employee->id}/user", [
            'name' => 'Karyawan Baru',
            'email' => 'karyawan.baru@example.com',
            'password' => 'kata-sandi-awal-123',
        ])
        ->assertOk();

    $newUser = $employee->fresh()->user;

    expect($newUser)->not->toBeNull()
        ->and(
            SecurityLog::query()
                ->where('event', SecurityLog::EVENT_USER_CREATED)
                ->where('user_id', $newUser->id)
                ->count(),
        )->toBe(1)
        ->and(SecurityLog::query()->where('event', SecurityLog::EVENT_PASSWORD_RESET)->count())->toBe(0)
        ->and(SecurityLog::query()->where('event', SecurityLog::EVENT_PASSWORD_CHANGED)->count())->toBe(0);
});

test('security log index accepts the password_changed event filter', function () {
    $admin = createTestUserWithPermissions(['security_log']);
    Sanctum::actingAs($admin, ['*']);

    $user = User::factory()->create();
    SecurityLog::query()->create([
        'event' => SecurityLog::EVENT_PASSWORD_CHANGED,
        'user_id' => $user->id,
        'metadata' => ['source' => 'self'],
    ]);

    getJson('/api/security-logs?event=password_changed')
        ->assertOk()
        ->assertJsonPath('data.0.event', 'password_changed');
});
