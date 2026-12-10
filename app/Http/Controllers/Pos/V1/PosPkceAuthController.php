<?php

namespace App\Http\Controllers\Pos\V1;

use App\Actions\SecurityLogs\RecordSecurityLogAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsurePosTerminalContext;
use App\Models\PosAuthSession;
use App\Models\PosTerminal;
use App\Models\SecurityLog;
use App\Models\User;
use App\Services\SocialAuth\SocialLoginPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/**
 * Autentikasi OAuth2 PKCE (S256) aplikasi kasir native (T6C-POS-PR4, #1248). Token hasil penukaran
 * hanya ber-ability `pos:operate` dan terikat satu terminal (lihat RejectRestrictedTokenOnGeneralApi).
 */
class PosPkceAuthController extends Controller
{
    private const SESSION_TTL_MINUTES = 10;

    private const CODE_TTL_MINUTES = 2;

    private const REDIRECT_MOBILE = 'posclient://auth/callback';

    private const REDIRECT_LOOPBACK = '#^http://127\.0\.0\.1:([1-9][0-9]{3,4})/auth/callback\z#D';

    private static function isAllowedRedirect(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        if ($value === self::REDIRECT_MOBILE) {
            return true;
        }

        return preg_match(self::REDIRECT_LOOPBACK, $value, $matches) === 1
            && (int) $matches[1] >= 1024
            && (int) $matches[1] <= 65535;
    }

    public function session(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code_challenge' => ['required', 'string', 'bail', 'regex:/^[A-Za-z0-9_-]{43,128}\z/D'],
            'code_challenge_method' => ['required', 'string', 'in:S256'],
            'state' => ['required', 'string', 'bail', 'regex:/^[A-Za-z0-9._~-]{16,128}\z/D'],
            'redirect_uri' => ['required', 'string', 'max:255', fn ($attribute, $value, $fail) => self::isAllowedRedirect($value) ?: $fail(__('pos.redirect_uri_invalid'))],
        ]);

        $session = PosAuthSession::query()->create([
            'auth_id' => (string) Str::uuid(),
            'code_challenge' => $data['code_challenge'],
            'code_challenge_method' => 'S256',
            'state' => $data['state'],
            'redirect_uri' => $data['redirect_uri'],
            'expires_at' => now()->addMinutes(self::SESSION_TTL_MINUTES),
        ]);

        return response()->json([
            'auth_id' => $session->auth_id,
            'state' => $session->state,
            'authorize_url' => '/login?' . http_build_query(['pos_auth_id' => $session->auth_id, 'state' => $session->state, 'pos_confirm' => 1]),
            'expires_at' => $session->expires_at->toIso8601String(),
        ], 201);
    }

    /**
     * Konfirmasi eksplisit di tablet bersama: password SELALU diverifikasi ulang walau sesi browser aktif.
     */
    public function authorizeSession(Request $request): JsonResponse
    {
        $data = $request->validate([
            'auth_id' => ['required', 'string', 'bail', 'uuid'],
            'state' => ['required', 'string', 'max:128'],
            'password' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'bail', 'email', 'max:255'],
            'two_factor_code' => ['nullable', 'string', 'max:32'],
            'terminal_ulid' => ['nullable', 'string', 'size:26', 'required_without:terminal_code'],
            'terminal_code' => ['nullable', 'string', 'max:64', 'required_without:terminal_ulid'],
            'company_id' => ['nullable', 'integer', 'min:1', 'required_with:terminal_code'],
        ]);

        if (! SocialLoginPolicy::passwordLoginEnabled()) {
            throw ApiErrorException::translated(403, 'pos.terminal_access_denied', 'pos.terminal_access_denied');
        }

        // Validasi sesi PKCE lebih dulu: endpoint tidak boleh menjadi oracle enumerasi
        // password/2FA/status terminal sebelum auth_id + state terbukti sah.
        $session = PosAuthSession::query()->where('auth_id', $data['auth_id'])->first();

        if (
            $session === null
            || $session->claimed_at !== null
            || $session->code_hash !== null
            || $session->expires_at->isPast()
            || ! hash_equals($session->state, (string) $data['state'])
        ) {
            throw ApiErrorException::translated(401, 'pos.pkce_invalid', 'pos.pkce_invalid');
        }

        $user = $this->verifiedUser($request, $data);
        $terminal = $this->resolveTerminal($data);

        if ($terminal === null || ! EnsurePosTerminalContext::userMayOperate($user, $terminal)) {
            throw ApiErrorException::translated(403, 'pos.terminal_access_denied', 'pos.terminal_access_denied');
        }

        if (! $terminal->is_active) {
            throw ApiErrorException::translated(403, 'pos.terminal_inactive', 'pos.terminal_inactive');
        }

        $code = Str::random(64);

        $redirectTo = DB::transaction(function () use ($data, $user, $terminal, $code): ?string {
            $session = PosAuthSession::query()->where('auth_id', $data['auth_id'])->lockForUpdate()->first();

            if (
                $session === null
                || $session->claimed_at !== null
                || $session->code_hash !== null
                || $session->expires_at->isPast()
                || ! hash_equals($session->state, $data['state'])
            ) {
                return null;
            }

            $session->forceFill([
                'code_hash' => hash('sha256', $code),
                'user_id' => $user->id,
                'pos_terminal_id' => $terminal->id,
                'code_expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES),
            ])->save();

            return $session->redirect_uri . '?' . http_build_query(['code' => $code, 'state' => $session->state]);
        });

        if ($redirectTo === null) {
            throw ApiErrorException::translated(401, 'pos.pkce_invalid', 'pos.pkce_invalid');
        }

        return response()->json(['redirect_to' => $redirectTo]);
    }

    public function exchange(Request $request): JsonResponse
    {
        $data = $request->validate([
            'auth_id' => ['required', 'string', 'bail', 'uuid'],
            'code' => ['required', 'string', 'max:128'],
            'code_verifier' => ['required', 'string', 'bail', 'regex:/^[A-Za-z0-9._~-]{43,128}\z/D'],
        ]);

        $session = DB::transaction(function () use ($data): ?PosAuthSession {
            $session = PosAuthSession::query()->where('auth_id', $data['auth_id'])->lockForUpdate()->first();

            if (
                $session === null
                || $session->claimed_at !== null
                || $session->code_hash === null
                || $session->code_expires_at === null
                || $session->code_expires_at->isPast()
                || $session->expires_at->isPast()
            ) {
                return null;
            }

            $computed = rtrim(strtr(base64_encode(hash('sha256', $data['code_verifier'], true)), '+/', '-_'), '=');
            $valid = hash_equals($session->code_hash, hash('sha256', $data['code']))
                && hash_equals($session->code_challenge, $computed);

            // Klaim atomik satu-kali; percobaan dengan verifier/kode salah juga menghanguskan sesi.
            $claimed = PosAuthSession::query()->whereKey($session->id)->whereNull('claimed_at')->update(['claimed_at' => now()]) === 1;

            return $valid && $claimed ? $session : null;
        });

        if ($session === null) {
            throw ApiErrorException::translated(401, 'pos.pkce_invalid', 'pos.pkce_invalid');
        }

        $user = User::query()->find($session->user_id);
        $terminal = PosTerminal::query()->find($session->pos_terminal_id);

        if ($user === null || $terminal === null || ! EnsurePosTerminalContext::userMayOperate($user, $terminal)) {
            throw ApiErrorException::translated(403, 'pos.terminal_access_denied', 'pos.terminal_access_denied');
        }

        if (! $terminal->is_active) {
            throw ApiErrorException::translated(403, 'pos.terminal_inactive', 'pos.terminal_inactive');
        }

        $newToken = $user->createToken('pos-terminal:' . $terminal->code, ['pos:operate']);
        $newToken->accessToken->forceFill(['pos_terminal_id' => $terminal->id])->save();

        app(RecordSecurityLogAction::class)->execute(
            SecurityLog::EVENT_LOGIN_SUCCESS,
            userId: $user->id,
            metadata: ['channel' => 'pos', 'pos_terminal_id' => $terminal->id],
            request: $request,
        );

        return response()->json([
            'access_token' => $newToken->plainTextToken,
            'token_type' => 'Bearer',
            'abilities' => ['pos:operate'],
            'terminal' => [
                'ulid' => $terminal->ulid,
                'code' => $terminal->code,
                'name' => $terminal->name,
                'branch_id' => $terminal->branch_id,
                'warehouse_id' => $terminal->warehouse_id,
            ],
        ]);
    }

    /**
     * Logout terminal penuh. Antrean belum tersinkron mewajibkan otorisasi supervisor cabang.
     */
    public function logout(Request $request): JsonResponse
    {
        $data = $request->validate([
            'has_unsynced_queue' => ['sometimes', 'boolean'],
            'supervisor_email' => ['nullable', 'string', 'max:255'],
            'supervisor_password' => ['nullable', 'string', 'max:255'],
        ]);

        if ((bool) ($data['has_unsynced_queue'] ?? false)) {
            $this->assertSupervisorAuthorized($request, $data);
        }

        return $this->revokeCurrentToken($request);
    }

    /**
     * Keluar sesi operator; pengikatan perangkat (PosTerminal) tidak disentuh.
     */
    public function logoutCashier(Request $request): JsonResponse
    {
        return $this->revokeCurrentToken($request);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function verifiedUser(Request $request, array $data): User
    {
        $email = isset($data['email']) ? Str::lower((string) $data['email']) : null;
        $throttleKey = 'pos-authorize:' . ($email ?? 'session') . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            throw ValidationException::withMessages(['password' => __('pos.auth_throttle', ['seconds' => RateLimiter::availableIn($throttleKey), 'minutes' => ceil(RateLimiter::availableIn($throttleKey) / 60)])]);
        }

        $user = $email !== null
            ? User::query()->whereRaw('LOWER(email) = ?', [$email])->first()
            : $request->user('sanctum');

        // User OAuth-only dapat ber-`password = null`: jangan pernah memanggil Hash::check untuknya.
        if (
            ! $user instanceof User
            || ! is_string($user->password)
            || $user->password === ''
            || ! Hash::check((string) $data['password'], $user->password)
        ) {
            RateLimiter::hit($throttleKey, 60);

            app(RecordSecurityLogAction::class)->execute(
                SecurityLog::EVENT_LOGIN_FAILED,
                userId: $user instanceof User ? $user->id : null,
                attemptedEmail: $email,
                metadata: ['channel' => 'pos', 'reason' => 'password'],
                request: $request,
            );

            throw ValidationException::withMessages(['password' => __('auth.failed')]);
        }

        if ($user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null) {
            $verified = isset($data['two_factor_code'])
                && app(TwoFactorAuthenticationProvider::class)->verify(decrypt($user->two_factor_secret), (string) $data['two_factor_code']);

            if (! $verified) {
                RateLimiter::hit($throttleKey, 60);

                app(RecordSecurityLogAction::class)->execute(
                    SecurityLog::EVENT_LOGIN_FAILED,
                    userId: $user->id,
                    attemptedEmail: $email ?? $user->email,
                    metadata: ['channel' => 'pos', 'reason' => 'two_factor'],
                    request: $request,
                );

                throw ValidationException::withMessages(['two_factor_code' => __('auth.failed')]);
            }
        }

        RateLimiter::clear($throttleKey);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveTerminal(array $data): ?PosTerminal
    {
        $query = PosTerminal::query();

        if (! empty($data['terminal_ulid'])) {
            return $query->where('ulid', $data['terminal_ulid'])->first();
        }

        return $query->where('company_id', (int) $data['company_id'])->where('code', $data['terminal_code'])->first();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertSupervisorAuthorized(Request $request, array $data): void
    {
        $user = $request->user();
        $terminal = $request->attributes->get(EnsurePosTerminalContext::ATTRIBUTE);
        $email = Str::lower((string) ($data['supervisor_email'] ?? ''));
        $password = (string) ($data['supervisor_password'] ?? '');
        $throttleKey = 'pos-supervisor:' . $user->id . '|' . $email . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            throw ApiErrorException::translated(403, 'pos.unsynced_logout_requires_supervisor', 'pos.unsynced_logout_requires_supervisor');
        }

        $supervisor = $email !== '' && $password !== ''
            ? User::query()->whereRaw('LOWER(email) = ?', [$email])->first()
            : null;

        $authorized = $supervisor instanceof User
            && $terminal instanceof PosTerminal
            && $supervisor->id !== $user->id
            && is_string($supervisor->password)
            && $supervisor->password !== ''
            && Hash::check($password, $supervisor->password)
            && EnsurePosTerminalContext::userHasTerminalPermission($supervisor, $terminal, 'pos.terminal.manage');

        if (! $authorized) {
            RateLimiter::hit($throttleKey, 60);

            app(RecordSecurityLogAction::class)->execute(
                SecurityLog::EVENT_LOGIN_FAILED,
                userId: $supervisor?->id,
                attemptedEmail: $email !== '' ? $email : null,
                metadata: [
                    'channel' => 'pos',
                    'pos_terminal_id' => $terminal instanceof PosTerminal ? $terminal->id : null,
                    'reason' => 'supervisor_authorization',
                ],
                request: $request,
            );

            throw ApiErrorException::translated(403, 'pos.unsynced_logout_requires_supervisor', 'pos.unsynced_logout_requires_supervisor');
        }

        RateLimiter::clear($throttleKey);
    }

    private function revokeCurrentToken(Request $request): JsonResponse
    {
        $terminal = $request->attributes->get(EnsurePosTerminalContext::ATTRIBUTE);

        $request->user()->currentAccessToken()->delete();

        app(RecordSecurityLogAction::class)->execute(
            SecurityLog::EVENT_LOGOUT,
            userId: $request->user()->id,
            metadata: [
                'channel' => 'pos',
                'pos_terminal_id' => $terminal instanceof PosTerminal ? $terminal->id : null,
            ],
            request: $request,
        );

        return response()->json(['message' => __('auth_api.logged_out')]);
    }
}
