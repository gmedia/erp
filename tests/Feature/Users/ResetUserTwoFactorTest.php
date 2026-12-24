<?php

use App\Actions\SocialAuth\CreateSocialLoginTicketAction;
use App\Models\Company;
use App\Models\Permission;
use App\Models\SecurityLog;
use App\Models\User;
use App\Notifications\GenericAppNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Fortify;
use Laravel\Sanctum\Sanctum;
use PragmaRX\Google2FA\Google2FA;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('users');

const RESET_2FA_SECRET = 'JBSWY3DPEHPK3PXP';
const RESET_2FA_RECOVERY_CODE = 'aaaaaaaaaa-1111111111';

function turnOnTwoFactor(User $user): User
{
    $user->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt(RESET_2FA_SECRET),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode([RESET_2FA_RECOVERY_CODE])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return $user;
}

function resetTwoFactor(User $target, array $payload = ['current_password' => 'password'], array $headers = []): TestResponse
{
    return postJson("/api/users/{$target->ulid}/two-factor/reset", $payload, $headers);
}

/**
 * Everything a refused reset must leave alone.
 */
function resetTwoFactorState(): array
{
    return array_map(
        fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(),
        [
            'users' => 'users',
            'tokens' => 'personal_access_tokens',
            'tickets' => 'social_login_tickets',
            'logs' => 'security_logs',
            'notifications' => 'notifications',
        ],
    );
}

function inAppResetNotifications(User $user): array
{
    return DB::table('notifications')
        ->where('notifiable_id', $user->id)
        ->where('data->event_key', 'security.two_factor_reset')
        ->whereNull('data->channel')
        ->pluck('data')
        ->map(fn (string $data): array => json_decode($data, true))
        ->all();
}

beforeEach(function () {
    Mail::fake();

    $this->company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->admin = createCompanyUser($this->company, ['user', 'user.reset_two_factor']);
    $this->target = turnOnTwoFactor(createCompanyUser($this->company, ['user']));
    $this->target->createToken('phone');
    $this->target->createToken('laptop');

    Sanctum::actingAs($this->admin, ['*']);
});

describe('a successful reset', function () {
    test('clears two factor, revokes the tokens, logs the administrator and notifies the user', function () {
        $this->admin->createToken('admin-laptop');

        $response = resetTwoFactor($this->target)->assertOk()->assertExactJson([
            'message' => "The user's two-factor authentication has been reset.",
        ]);

        $target = $this->target->fresh();
        expect($target->two_factor_secret)->toBeNull()
            ->and($target->two_factor_recovery_codes)->toBeNull()
            ->and($target->two_factor_confirmed_at)->toBeNull()
            ->and($target->tokens()->count())->toBe(0)
            ->and($this->admin->tokens()->count())->toBe(1);

        $log = SecurityLog::query()->sole();
        expect($log->event)->toBe(SecurityLog::EVENT_TWO_FACTOR_RESET)
            ->and($log->user_id)->toBe($target->id)
            ->and($log->metadata)->toBe(['reset_by_user_id' => $this->admin->id]);

        $notifications = inAppResetNotifications($target);
        expect($notifications)->toHaveCount(1)
            ->and($notifications[0]['title'])->toBe('Your two-factor authentication was reset')
            ->and($notifications[0]['body'])->toContain('administrator')
            ->and($notifications[0]['target_url'])->toBe('/settings/two-factor');

        Mail::assertQueuedCount(1);
        Mail::assertQueued(
            GenericAppNotification::class,
            fn (GenericAppNotification $mail): bool => $mail->recipientEmail === $target->email
                && $mail->eventKey === 'security.two_factor_reset',
        );

        foreach ([RESET_2FA_SECRET, RESET_2FA_RECOVERY_CODE, 'two_factor_secret'] as $secret) {
            expect($response->getContent())->not->toContain($secret)
                ->and($log->toJson())->not->toContain($secret)
                ->and(json_encode($notifications))->not->toContain($secret);
        }
    });

    test('lets the user sign in with the password only', function () {
        postJson('/api/login', ['email' => $this->target->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('requires_two_factor', true);

        resetTwoFactor($this->target)->assertOk();

        postJson('/api/login', ['email' => $this->target->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonStructure(['token', 'user'])
            ->assertJsonMissingPath('requires_two_factor');
    });

    test('notifies again when the user turned two factor back on and needs a second reset', function () {
        resetTwoFactor($this->target)->assertOk();
        turnOnTwoFactor($this->target->fresh());
        resetTwoFactor($this->target)->assertOk();

        expect(inAppResetNotifications($this->target))->toHaveCount(2);
        Mail::assertQueuedCount(2);
    });

    test('answers and notifies in Indonesian', function () {
        resetTwoFactor($this->target, headers: ['X-Locale' => 'id'])
            ->assertOk()
            ->assertJsonPath('message', 'Autentikasi dua faktor pengguna sudah direset.');

        expect(inAppResetNotifications($this->target)[0]['title'])->toBe('Autentikasi dua faktor Anda direset');
    });

    test('works for an account without an employee', function () {
        $account = turnOnTwoFactor(User::factory()->create());

        resetTwoFactor($account)->assertOk();

        expect($account->fresh()->hasConfirmedTwoFactor())->toBeFalse();
    });
});

describe('sign-ins that were waiting for a code', function () {
    test('a password login ticket stops working', function () {
        $ticket = postJson('/api/login', ['email' => $this->target->email, 'password' => 'password'])
            ->assertOk()
            ->json('two_factor_ticket');

        resetTwoFactor($this->target)->assertOk();

        postJson('/api/login/two-factor/verify', [
            'ticket' => $ticket,
            'code' => app(Google2FA::class)->getCurrentOtp(RESET_2FA_SECRET),
        ])->assertStatus(422)->assertJsonPath('error_code', 'two_factor.ticket_invalid');

        expect($this->target->tokens()->count())->toBe(0);
    });

    test('a social login ticket cannot be exchanged without its code', function () {
        $issue = fn (User $user, string $nonce): string => app(CreateSocialLoginTicketAction::class)
            ->execute($user, request(), $nonce, 'google', 'workspace');
        $ticket = $issue($this->target, 'nonce-reset-target');
        $otherTicket = $issue($this->admin, 'nonce-reset-admin');

        resetTwoFactor($this->target)->assertOk();

        postJson('/api/social/exchange', [], ['X-Social-Ticket-Token' => $ticket])
            ->assertStatus(401)
            ->assertJsonPath('error_code', 'ticket_invalid');
        expect($this->target->tokens()->count())->toBe(0);

        postJson('/api/social/exchange', [], ['X-Social-Ticket-Token' => $otherTicket])->assertOk();
    });
});

describe('refusals change nothing', function () {
    beforeEach(function () {
        $this->assertRefused = function (User $target, array $payload, int $status, string $errorCode): void {
            $before = resetTwoFactorState();

            resetTwoFactor($target, $payload)->assertStatus($status)->assertJsonPath('error_code', $errorCode);

            expect(resetTwoFactorState())->toBe($before);
            Mail::assertNothingOutgoing();
        };
    });

    test('a user of another company looks exactly like one that does not exist', function (array $payload) {
        $foreign = turnOnTwoFactor(createCompanyUser(Company::factory()->create(), ['journal_entry']));

        ($this->assertRefused)($foreign, $payload, 404, 'two_factor.user_not_found');

        $unknown = postJson('/api/users/' . strtolower((string) Str::ulid()) . '/two-factor/reset', $payload);

        expect($unknown->status())->toBe(404)
            ->and($unknown->json())->toBe(resetTwoFactor($foreign, $payload)->json());
    })->with([
        'valid password' => [['current_password' => 'password']],
        'wrong password' => [['current_password' => 'wrong']],
        'no password' => [[]],
    ]);

    test('the own account is refused before the password is checked', function (array $payload) {
        turnOnTwoFactor($this->admin);

        ($this->assertRefused)($this->admin, $payload, 422, 'two_factor.reset_self_forbidden');
    })->with([
        'valid password' => [['current_password' => 'password']],
        'wrong password' => [['current_password' => 'wrong']],
    ]);

    test('a user with more permissions is refused before the password is checked', function (array $payload) {
        $superior = turnOnTwoFactor(createCompanyUser($this->company, ['user', 'journal_entry']));

        ($this->assertRefused)($superior, $payload, 403, 'two_factor.reset_escalation_forbidden');
    })->with([
        'valid password' => [['current_password' => 'password']],
        'wrong password' => [['current_password' => 'wrong']],
    ]);

    test('the administrator must confirm with their own password', function (array $payload) {
        $this->target->forceFill(['password' => 'target-password'])->save();

        ($this->assertRefused)($this->target, $payload, 422, 'two_factor.password_invalid');
    })->with([
        'missing' => [[]],
        'wrong' => [['current_password' => 'wrong']],
        'password of the target' => [['current_password' => 'target-password']],
    ]);

    test('an administrator without a password is told to set one', function () {
        $this->admin->forceFill(['password' => null])->save();

        ($this->assertRefused)($this->target, ['current_password' => 'password'], 422, 'two_factor.password_required');
    });

    test('a user without active two factor is refused', function (bool $setupStarted) {
        $this->target->forceFill([
            'two_factor_confirmed_at' => null,
            ...($setupStarted ? [] : ['two_factor_secret' => null, 'two_factor_recovery_codes' => null]),
        ])->save();

        ($this->assertRefused)($this->target, ['current_password' => 'password'], 422, 'two_factor.not_enabled');
    })->with(['off' => [false], 'setup never confirmed' => [true]]);

    test('the dedicated permission is required', function () {
        Sanctum::actingAs(createCompanyUser($this->company, ['user', 'user.edit']), ['*']);

        ($this->assertRefused)($this->target, ['current_password' => 'password'], 403, 'permission.denied');
    });

    test('a token is required', function () {
        $this->app['auth']->forgetGuards();
        $before = resetTwoFactorState();

        resetTwoFactor($this->target)->assertUnauthorized();

        expect(resetTwoFactorState())->toBe($before);
    });
});

test('password guesses are limited to ten a minute', function () {
    foreach (range(1, 10) as $ignored) {
        resetTwoFactor($this->target, ['current_password' => 'wrong'])->assertStatus(422);
    }

    resetTwoFactor($this->target)->assertStatus(429);

    expect($this->target->fresh()->hasConfirmedTwoFactor())->toBeTrue();
});

test('the security log can be filtered by the reset event', function () {
    resetTwoFactor($this->target)->assertOk();
    SecurityLog::factory()->create(['event' => SecurityLog::EVENT_LOGOUT, 'user_id' => $this->target->id]);
    Sanctum::actingAs(createCompanyUser($this->company, ['security_log']), ['*']);

    getJson('/api/security-logs?event=two_factor_reset')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.user_id', $this->target->id)
        ->assertJsonPath('data.0.metadata.reset_by_user_id', $this->admin->id);
});

test('the users table exposes only a two factor flag, without a query per row', function () {
    $countQueries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        getJson('/api/users/table?per_page=100')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $queries = $countQueries();

    User::factory()->count(3)->create()->each(fn (User $user): User => turnOnTwoFactor($user));

    expect($countQueries())->toBe($queries);

    $response = getJson('/api/users/table?per_page=100')->assertOk();
    $rows = collect($response->json('data'))->keyBy('id');

    expect($rows[$this->target->id]['two_factor_enabled'])->toBeTrue()
        ->and($rows[$this->admin->id]['two_factor_enabled'])->toBeFalse()
        ->and($rows[$this->target->id])
        ->not->toHaveKeys(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']);
});

test('the permission migration can be repeated and rolled back, and grants the permission to nobody', function () {
    $migration = require database_path('migrations/2027_06_01_000100_add_user_reset_two_factor_permission.php');
    $find = fn (): ?Permission => Permission::query()->where('name', 'user.reset_two_factor')->first();

    $migration->down();
    $migration->down();
    expect($find())->toBeNull()
        ->and(Permission::query()->whereIn('name', ['user', 'user.edit'])->count())->toBe(2);

    $migration->up();
    $migration->up();
    $permission = $find();
    expect($permission->parent_id)->toBe(Permission::query()->where('name', 'user')->value('id'))
        ->and(DB::table('employee_permission')->where('permission_id', $permission->id)->exists())->toBeFalse();
});
