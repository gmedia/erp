<?php

namespace App\Services\TwoFactor;

use App\Actions\SecurityLogs\DetectFailedLoginBurstAction;
use App\Actions\SecurityLogs\RecordSecurityLogAction;
use App\Actions\TwoFactor\VerifyTwoFactorCredentialAction;
use App\Exceptions\ApiErrorException;
use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Second step of POST /api/login. The password step hands out an opaque ticket instead of a token;
 * only its SHA-256 hash is kept, in the cache. A ticket works once, for 5 minutes, and dies after
 * 5 wrong codes.
 */
class LoginTwoFactorChallenge
{
    public const TTL_SECONDS = 300;

    public const MAX_ATTEMPTS_PER_TICKET = 5;

    /** Someone who knows the password can request new tickets forever, so guesses are also capped per account. */
    public const MAX_FAILURES_PER_ACCOUNT = 10;

    public const ACCOUNT_LOCK_SECONDS = 900;

    private const LOCK_SECONDS = 10;

    private const LOCK_WAIT_SECONDS = 5;

    public function __construct(
        private readonly VerifyTwoFactorCredentialAction $verifier,
        private readonly RecordSecurityLogAction $recorder,
        private readonly DetectFailedLoginBurstAction $burstDetector,
    ) {
        // Intentionally empty. Dependencies are assigned via promoted properties.
    }

    public function issue(User $user, string $deviceName): string
    {
        $ticket = Str::random(64);

        Cache::put($this->ticketKey($ticket), [
            'user_id' => $user->id,
            'device_name' => $deviceName,
            'password_fingerprint' => $this->passwordFingerprint($user),
            'attempts' => 0,
            'expires_at' => now()->addSeconds(self::TTL_SECONDS)->getTimestamp(),
        ], self::TTL_SECONDS);

        return $ticket;
    }

    /**
     * Uses up the ticket and returns who may receive a token.
     *
     * @return array{user: User, device_name: string}
     */
    public function redeem(string $ticket, ?string $code, ?string $recoveryCode, Request $request): array
    {
        $payload = Cache::get($this->ticketKey($ticket));

        if ($payload === null) {
            $this->rejectTicket($request);
        }

        // Locked per account, not per ticket: two tickets must not redeem the same TOTP code at once.
        try {
            return Cache::lock('login-2fa:lock:' . $payload['user_id'], self::LOCK_SECONDS)->block(
                self::LOCK_WAIT_SECONDS,
                fn (): array => $this->redeemLocked($ticket, $code, $recoveryCode, $request),
            );
        } catch (LockTimeoutException) {
            throw ApiErrorException::translated(409, 'concurrency.conflict', 'concurrency.conflict');
        }
    }

    /**
     * @return array{user: User, device_name: string}
     */
    private function redeemLocked(string $ticket, ?string $code, ?string $recoveryCode, Request $request): array
    {
        $key = $this->ticketKey($ticket);
        $payload = Cache::get($key);
        $user = $payload === null ? null : User::query()->find($payload['user_id']);

        // 2FA switched off or password changed after step one: the ticket no longer proves anything.
        if (
            $user === null
            || ! $user->hasConfirmedTwoFactor()
            || ! hash_equals($payload['password_fingerprint'], $this->passwordFingerprint($user))
        ) {
            Cache::forget($key);
            $this->rejectTicket($request, $user);
        }

        if (RateLimiter::tooManyAttempts($this->accountKey($user), self::MAX_FAILURES_PER_ACCOUNT)) {
            throw ApiErrorException::translated(429, 'two_factor.account_locked', 'two_factor.account_locked');
        }

        $factor = $this->verifier->execute($user, $code, $recoveryCode);

        if ($factor === null) {
            $this->rejectCode($key, $payload, $user, $recoveryCode !== null, $request);
        }

        Cache::forget($key);
        RateLimiter::clear($this->accountKey($user));

        // The token is minted without Laravel's Login event, so the success is recorded here.
        $this->recorder->execute(
            SecurityLog::EVENT_LOGIN_SUCCESS,
            userId: $user->id,
            metadata: ['method' => 'two_factor', 'factor' => $factor],
            request: $request,
        );

        return ['user' => $user, 'device_name' => $payload['device_name']];
    }

    /**
     * @param  array{user_id: int, device_name: string, password_fingerprint: string, attempts: int, expires_at: int}  $payload
     */
    private function rejectCode(string $key, array $payload, User $user, bool $usedRecoveryCode, Request $request): never
    {
        RateLimiter::hit($this->accountKey($user), self::ACCOUNT_LOCK_SECONDS);

        $payload['attempts']++;
        $remainingSeconds = $payload['expires_at'] - now()->getTimestamp();
        $ticketIsDead = $payload['attempts'] >= self::MAX_ATTEMPTS_PER_TICKET || $remainingSeconds <= 0;

        // Written back with the time that is left, so wrong codes never extend the ticket.
        $ticketIsDead ? Cache::forget($key) : Cache::put($key, $payload, $remainingSeconds);

        $this->recordFailure($request, $user, [
            'reason' => 'code_invalid',
            'factor' => $usedRecoveryCode
                ? VerifyTwoFactorCredentialAction::FACTOR_RECOVERY_CODE
                : VerifyTwoFactorCredentialAction::FACTOR_TOTP,
        ]);

        if ($ticketIsDead) {
            throw ApiErrorException::translated(422, 'two_factor.attempts_exceeded', 'two_factor.attempts_exceeded');
        }

        throw ApiErrorException::translated(422, 'two_factor.code_invalid', 'two_factor.code_invalid');
    }

    private function rejectTicket(Request $request, ?User $user = null): never
    {
        $this->recordFailure($request, $user, ['reason' => 'ticket_invalid']);

        throw ApiErrorException::translated(422, 'two_factor.ticket_invalid', 'two_factor.ticket_invalid');
    }

    /**
     * @param  array<string, string>  $metadata
     */
    private function recordFailure(Request $request, ?User $user, array $metadata): void
    {
        $this->recorder->execute(
            SecurityLog::EVENT_LOGIN_FAILED,
            userId: $user?->id,
            attemptedEmail: $user?->email,
            metadata: ['method' => 'two_factor', ...$metadata],
            request: $request,
        );

        if ($user !== null) {
            $this->burstDetector->execute($user->email, $request->ip());
        }
    }

    private function passwordFingerprint(User $user): string
    {
        return hash('sha256', (string) $user->password);
    }

    private function ticketKey(string $ticket): string
    {
        return 'login-2fa:ticket:' . hash('sha256', $ticket);
    }

    private function accountKey(User $user): string
    {
        return 'login-2fa:failures:' . $user->id;
    }
}
