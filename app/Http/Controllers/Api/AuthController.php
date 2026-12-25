<?php

namespace App\Http\Controllers\Api;

use App\Actions\SecurityLogs\RecordSecurityLogAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\VerifyLoginTwoFactorRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Employee;
use App\Models\Menu;
use App\Models\SecurityLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\SocialAuth\SocialLoginPolicy;
use App\Services\TwoFactor\LoginTwoFactorChallenge;
use App\Support\BrandingStorage;
use App\Support\I18n\LocaleCatalog;
use App\Theme\ThemePresets;
use Illuminate\Auth\Events\Failed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

class AuthController extends Controller
{
    /**
     * Handle an incoming authentication request. A user with confirmed 2FA gets a challenge ticket
     * instead of a token and finishes at verifyTwoFactor().
     */
    public function login(Request $request, LoginTwoFactorChallenge $challenge)
    {
        if (! SocialLoginPolicy::passwordLoginEnabled()) {
            return response()->json(['message' => __('Password login is disabled.')], 403);
        }

        $credentials = $request->only('email', 'password');

        $guard = Auth::guard('web');

        // Not attempt(): it fires Login, which would log a successful login before the second factor.
        if (! $guard->validate($credentials)) {
            event(new Failed('web', $guard->getLastAttempted(), $credentials));

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        /** @var User $user */
        $user = $guard->getLastAttempted();

        if (config('hashing.rehash_on_login', true)) {
            $guard->getProvider()->rehashPasswordIfRequired($user, $credentials);
        }

        $deviceName = $request->post('device_name', 'mobile_app');

        if ($user->hasConfirmedTwoFactor()) {
            return response()->json([
                'requires_two_factor' => true,
                'two_factor_ticket' => $challenge->issue($user, $deviceName),
            ]);
        }

        $guard->login($user);

        return $this->tokenResponse($user, $deviceName);
    }

    /**
     * Second login step: exchange the ticket plus a TOTP or recovery code for a token.
     */
    public function verifyTwoFactor(
        VerifyLoginTwoFactorRequest $request,
        LoginTwoFactorChallenge $challenge,
    ): JsonResponse {
        if (! SocialLoginPolicy::passwordLoginEnabled()) {
            return response()->json(['message' => __('Password login is disabled.')], 403);
        }

        $login = $challenge->redeem(
            $request->validated('ticket'),
            $request->validated('code'),
            $request->validated('recovery_code'),
            $request,
        );

        return $this->tokenResponse($login['user'], $login['device_name']);
    }

    /**
     * Get the authenticated User along with shared app data.
     */
    public function me(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => __('auth_api.unauthenticated')], 401);
        }

        $employee = $user->employee;

        if (! $user->relationLoaded('employee')
            || ($employee instanceof Employee && ! array_key_exists('employments_min_hire_date', $employee->getAttributes()))) {
            $loaded = $user->employee()
                ->getQuery()
                ->withMin('employments', 'hire_date')
                ->first();

            $employee = $loaded instanceof Employee ? $loaded : null;
            $user->setRelation('employee', $employee);
        }

        $employee?->load([
            'permissions:id,name,display_name',
            'currentEmployment:id,employee_id,branch_id',
        ]);

        if ($employee && $employee->relationLoaded('permissions')) {
            foreach ($employee->permissions as $permission) {
                $permission->makeHidden('pivot');
            }
        }

        [
            'companyName' => $companyName,
            'companyLogoUrl' => $companyLogoUrl,
            'themePreset' => $themePreset,
            'regionalSettings' => $regionalSettings,
            'contextualHelpEnabled' => $contextualHelpEnabled,
        ] = $this->resolveSharedSettings();
        $pendingApprovalsCount = $this->resolvePendingApprovalsCount($user->id);
        $menus = $this->resolveMenus($employee);
        $locale = $this->resolveTranslationsLocale();
        $translationsVersion = LocaleCatalog::version($locale);

        $responseUser = clone $user;
        $responseUser->unsetRelation('employee');
        $responseUser->setAttribute('two_factor_enabled', $user->hasConfirmedTwoFactor());
        $responseUser->setAttribute('has_password', $user->hasPassword());

        $payload = [
            'user' => $responseUser,
            'employee' => $employee,
            'companyName' => $companyName,
            'companyLogoUrl' => $companyLogoUrl,
            'themePreset' => $themePreset,
            'regionalSettings' => $regionalSettings,
            'contextualHelpEnabled' => $contextualHelpEnabled,
            'menus' => $menus,
            'pendingApprovalsCount' => $pendingApprovalsCount,
            'translations_version' => $translationsVersion,
        ];

        if ($this->shouldIncludeTranslations($request)) {
            $payload['translations'] = LocaleCatalog::loadCached($locale);
        }

        $payload['locale'] = $locale;

        $response = response()->json($payload);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * Public translations for the request locale (used before login).
     */
    public function translations(Request $request)
    {
        $locale = $this->resolveTranslationsLocale();
        $version = LocaleCatalog::version($locale);
        $etag = "{$locale}-{$version}";
        $vary = 'X-Locale, Accept-Language';

        $probe = response()->make('', 200);
        $probe->setEtag($etag);
        $probe->headers->set('Vary', $vary);
        $probe->headers->set('Cache-Control', 'public, no-cache');

        if ($probe->isNotModified($request)) {
            return $probe;
        }

        $response = response()->json([
            'locale' => $locale,
            'version' => $version,
            'translations_version' => $version,
            'translations' => LocaleCatalog::loadCached($locale),
        ]);
        $response->setEtag($etag);
        $response->headers->set('Vary', $vary);
        $response->headers->set('Cache-Control', 'public, no-cache');

        return $response;
    }

    /**
     * Public branding and theme used before login (e.g. the login page).
     */
    public function appConfig()
    {
        [
            'companyName' => $companyName,
            'companyLogoUrl' => $companyLogoUrl,
            'themePreset' => $themePreset,
        ] = $this->resolveSharedSettings();

        return response()->json([
            'companyName' => $companyName,
            'companyLogoUrl' => $companyLogoUrl,
            'themePreset' => $themePreset,
        ]);
    }

    /**
     * Destroy an authenticated session.
     */
    public function logout(Request $request)
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        if ($user) {
            $user->deviceTokens()->delete();
        }

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        if ($user) {
            // Token-based (Sanctum) logout does not dispatch Laravel's Logout event, so record it here.
            app(RecordSecurityLogAction::class)->execute(
                SecurityLog::EVENT_LOGOUT,
                userId: $user->id,
                request: $request,
            );
        }

        return response()->json(['message' => __('auth_api.logged_out')]);
    }

    /**
     * Handle an incoming password reset link request.
     */
    public function forgotPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $status = Password::sendResetLink(
            $request->only('email')
        );

        return $status === Password::RESET_LINK_SENT
                    ? response()->json(['status' => __($status)])
                    : response()->json(['errors' => ['email' => [__($status)]]], 422);
    }

    /**
     * Handle an incoming new password request.
     */
    public function resetPassword(Request $request)
    {
        $request->validate([
            'token' => 'required',
            'email' => 'required|email',
            'password' => 'required|string|confirmed|min:8',
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user, $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                ])->setRememberToken(Str::random(60));
                $user->save();
            }
        );

        // PasswordBroker::reset does not dispatch Illuminate\Auth\Events\PasswordReset, so log and
        // revoke tokens explicitly on success only (one row, never via the listener).
        if ($status === Password::PASSWORD_RESET) {
            $user = User::query()->where('email', $request->string('email'))->first();

            if ($user !== null) {
                $user->tokens()->delete();

                app(RecordSecurityLogAction::class)->execute(
                    SecurityLog::EVENT_PASSWORD_RESET,
                    userId: $user->id,
                    request: $request,
                );
            }
        }

        return $status === Password::PASSWORD_RESET
                    ? response()->json(['status' => __($status)])
                    : response()->json(['errors' => ['email' => [__($status)]]], 422);
    }

    /**
     * @return array{
     *     companyName: string,
     *     companyLogoUrl: string|null,
     *     themePreset: string,
     *     regionalSettings: array<string, mixed>,
     *     contextualHelpEnabled: bool
     * }
     */
    protected function resolveSharedSettings(): array
    {
        try {
            $settings = Setting::getManyCached();
            $companyName = (string) ($settings['company_name'] ?? config('app.name', 'Laravel'));
            $logoPath = $settings['company_logo_path'] ?? null;
            $companyLogoUrl = (! is_string($logoPath) || $logoPath === '')
                ? null
                : BrandingStorage::url($logoPath);

            return [
                'companyName' => $companyName,
                'companyLogoUrl' => $companyLogoUrl,
                'themePreset' => ThemePresets::normalize($settings['theme_preset'] ?? null),
                'regionalSettings' => [
                    'currency' => $settings['currency'] ?? 'IDR',
                    'date_format' => $settings['date_format'] ?? 'd/m/Y',
                    'number_format_decimal' => $settings['number_format_decimal'] ?? ',',
                    'number_format_thousand' => $settings['number_format_thousand'] ?? '.',
                    'number_format_hide_decimal' => (bool) ($settings['number_format_hide_decimal'] ?? false),
                ],
                'contextualHelpEnabled' => (bool) ($settings['contextual_help_enabled'] ?? true),
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'companyName' => config('app.name', 'Laravel'),
                'companyLogoUrl' => null,
                'themePreset' => ThemePresets::DEFAULT,
                'regionalSettings' => $this->defaultRegionalSettings(),
                'contextualHelpEnabled' => true,
            ];
        }
    }

    protected function resolvePendingApprovalsCount(?int $userId): int
    {
        if (! $userId) {
            return 0;
        }

        try {
            return ApprovalRequestStep::pendingInboxForUser($userId)->count();
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function resolveMenus(?Employee $employee): array
    {
        if (! $employee) {
            return [];
        }

        try {
            $permissionIds = $employee->relationLoaded('permissions')
                ? $employee->permissions->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all()
                : $employee->permissions()->pluck('permissions.id')->map(static fn (mixed $id): int => (int) $id)->all();
            $allowedPermissions = array_fill_keys($permissionIds, true);

            // Build the tree from the cached raw menu catalog so arbitrary nesting
            // never hydrates Eloquent models or triggers N+1 queries per request.
            $menusByParent = [];
            foreach (Menu::cachedCatalog() as $menu) {
                $menusByParent[$menu['parent_id'] ?? 0][] = $menu;
            }

            $buildTree = function (?int $parentId) use (&$buildTree, $menusByParent, $allowedPermissions): array {
                $visible = [];

                foreach ($menusByParent[$parentId ?? 0] ?? [] as $menu) {
                    $isAllowed = $menu['permission_ids'] === [];

                    if (! $isAllowed) {
                        foreach ($menu['permission_ids'] as $permissionId) {
                            if (isset($allowedPermissions[(int) $permissionId])) {
                                $isAllowed = true;

                                break;
                            }
                        }
                    }

                    if (! $isAllowed) {
                        continue;
                    }

                    $visible[] = [
                        'name' => $menu['name'],
                        'display_name' => $menu['display_name'],
                        'icon' => $menu['icon'],
                        'url' => Menu::normalizeUrl($menu['url']),
                        'children' => $buildTree((int) $menu['id']),
                    ];
                }

                return $visible;
            };

            return $buildTree(null);
        } catch (Throwable $e) {
            report($e);

            if ($this->usesTestingAuthFallbacks()) {
                return [];
            }

            throw $e;
        }
    }

    protected function usesTestingAuthFallbacks(): bool
    {
        return app()->environment('testing');
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaultRegionalSettings(): array
    {
        return [
            'currency' => 'IDR',
            'date_format' => 'd/m/Y',
            'number_format_decimal' => ',',
            'number_format_thousand' => '.',
            'number_format_hide_decimal' => false,
        ];
    }

    private function tokenResponse(User $user, string $deviceName): JsonResponse
    {
        return response()->json([
            'token' => $user->createToken($deviceName)->plainTextToken,
            'user' => $user->load('employee'),
        ]);
    }

    private function resolveTranslationsLocale(): string
    {
        $locale = app()->getLocale();

        return LocaleCatalog::files($locale) === [] ? 'en' : $locale;
    }

    private function shouldIncludeTranslations(Request $request): bool
    {
        $value = $request->header('X-Include-Translations');

        if ($value === null || $value === '') {
            $value = $request->query('include_translations');
        }

        if (! is_scalar($value)) {
            return true;
        }

        return ! in_array(strtolower(trim((string) $value)), ['0', 'false'], true);
    }
}
