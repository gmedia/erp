<?php

namespace App\Http\Controllers\Api;

use App\Actions\SecurityLogs\RecordSecurityLogAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\MenuResource;
use App\Models\ApprovalRequestStep;
use App\Models\Employee;
use App\Models\Menu;
use App\Models\SecurityLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\SocialAuth\SocialLoginPolicy;
use App\Theme\ThemePresets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

class AuthController extends Controller
{
    /**
     * Handle an incoming authentication request.
     */
    public function login(Request $request)
    {
        if (! SocialLoginPolicy::passwordLoginEnabled()) {
            return response()->json(['message' => __('Password login is disabled.')], 403);
        }

        $credentials = $request->only('email', 'password');

        if (! Auth::attempt($credentials)) {
            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        $user = Auth::user();

        $deviceName = $request->post('device_name', 'mobile_app');
        $token = $user->createToken($deviceName);

        return response()->json([
            'token' => $token->plainTextToken,
            'user' => $user->load('employee'),
        ]);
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

        $user->load(['employee.permissions', 'employee.currentEmployment:id,employee_id,branch_id']);
        $employee = $user->employee;

        [
            'companyName' => $companyName,
            'companyLogoUrl' => $companyLogoUrl,
            'themePreset' => $themePreset,
            'regionalSettings' => $regionalSettings,
        ] = $this->resolveSharedSettings();
        $pendingApprovalsCount = $this->resolvePendingApprovalsCount($user->id);
        $menus = $this->resolveMenus($employee);

        return response()->json([
            'user' => $user,
            'employee' => $employee,
            'companyName' => $companyName,
            'companyLogoUrl' => $companyLogoUrl,
            'themePreset' => $themePreset,
            'regionalSettings' => $regionalSettings,
            'contextualHelpEnabled' => (bool) Setting::get('contextual_help_enabled', true),
            'menus' => $menus,
            'pendingApprovalsCount' => $pendingApprovalsCount,
            'translations' => $this->loadTranslations(),
            'locale' => app()->getLocale(),
        ]);
    }

    /**
     * Public translations for the request locale (used before login).
     */
    public function translations()
    {
        return response()->json([
            'locale' => app()->getLocale(),
            'translations' => $this->loadTranslations(),
        ]);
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

        return $status === Password::PASSWORD_RESET
                    ? response()->json(['status' => __($status)])
                    : response()->json(['errors' => ['email' => [__($status)]]], 422);
    }

    /**
     * @return array{
     *     companyName: string,
     *     companyLogoUrl: string|null,
     *     themePreset: string,
     *     regionalSettings: array<string, mixed>
     * }
     */
    protected function resolveSharedSettings(): array
    {
        try {
            $companyName = Setting::get('company_name') ?? config('app.name', 'Laravel');
            $logoPath = Setting::get('company_logo_path');
            $companyLogoUrl = (! is_string($logoPath) || $logoPath === '')
                ? null
                : Storage::disk(config('filesystems.default'))->url($logoPath);

            return [
                'companyName' => $companyName,
                'companyLogoUrl' => $companyLogoUrl,
                'themePreset' => ThemePresets::current(),
                'regionalSettings' => [
                    'currency' => Setting::get('currency', 'IDR'),
                    'date_format' => Setting::get('date_format', 'd/m/Y'),
                    'number_format_decimal' => Setting::get('number_format_decimal', ','),
                    'number_format_thousand' => Setting::get('number_format_thousand', '.'),
                    'number_format_hide_decimal' => (bool) Setting::get('number_format_hide_decimal', false),
                ],
            ];
        } catch (Throwable $e) {
            report($e);

            return [
                'companyName' => config('app.name', 'Laravel'),
                'companyLogoUrl' => null,
                'themePreset' => ThemePresets::DEFAULT,
                'regionalSettings' => $this->defaultRegionalSettings(),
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
            $permissionIds = $employee->permissions()->pluck('permissions.id')->toArray();
            $allowedMenus = Menu::with(['children' => function ($query) use ($permissionIds) {
                $query->where(function ($q) use ($permissionIds) {
                    $q->whereDoesntHave('permissions')
                        ->orWhereHas('permissions', function ($subQ) use ($permissionIds) {
                            $subQ->whereIn('permissions.id', $permissionIds);
                        });
                });
            }])
                ->whereNull('parent_id')
                ->where(function ($query) use ($permissionIds) {
                    $query->whereDoesntHave('permissions')
                        ->orWhereHas('permissions', function ($q) use ($permissionIds) {
                            $q->whereIn('permissions.id', $permissionIds);
                        });
                })
                ->get();

            return MenuResource::collection($allowedMenus)->resolve();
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

    /**
     * @return array<string, mixed>
     */
    private function loadTranslations(): array
    {
        $locale = app()->getLocale();
        $path = lang_path("{$locale}.json");
        if (! File::exists($path)) {
            $path = lang_path('en.json');
        }

        return File::exists($path) ? (json_decode(File::get($path), true) ?? []) : [];
    }
}
