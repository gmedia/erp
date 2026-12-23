<?php

namespace App\Providers;

use App\Actions\AuditLog\LogCompanyActivityAction;
use App\Contracts\FcmAccessTokenProvider;
use App\Contracts\PushSender;
use App\Models\PosTerminal;
use App\Models\Setting;
use App\Models\User;
use App\Services\Assistant\Llm\FakeLlmClient;
use App\Services\Assistant\Llm\LlmClient;
use App\Services\Assistant\Llm\OpenAiCompatibleClient;
use App\Services\Push\FcmPushSender;
use App\Services\Push\GoogleServiceAccountTokenProvider;
use App\Services\Push\LogPushSender;
use App\Services\SocialAuth\Providers\GoogleProvider;
use App\Services\SocialAuth\Providers\MicrosoftProvider;
use App\Services\Webhooks\SystemWebhookDnsResolver;
use App\Services\Webhooks\WebhookDnsResolver;
use App\Support\BrandingStorage;
use App\Support\DocumentNumberResolver;
use App\Support\I18n\ModularFileLoader;
use App\Support\Telemetry\OtlpJsonExporter;
use App\Support\Telemetry\OtlpRequestMiddleware;
use App\Support\Telemetry\TelemetryRedactor;
use App\Support\Telemetry\TelemetrySpanContext;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Contracts\Translation\Loader;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\TranslationServiceProvider;
use Laravel\Octane\Contracts\OperationTerminated;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Socialite\Facades\Socialite;
use ReflectionClass;
use SocialiteProviders\Manager\Config;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register DB/Queue/Octane listeners once per application instance.
     *
     * Public so tests can toggle `opentelemetry.enabled` after boot and then
     * register listeners cleanly.
     */
    public static function registerRuntimeListeners(): void
    {
        if (! config('opentelemetry.enabled', false)) {
            return;
        }

        $app = app();

        if ($app->bound('telemetry.runtime_listeners_registered')) {
            return;
        }

        $app->instance('telemetry.runtime_listeners_registered', true);

        DB::listen(static function (QueryExecuted $query): void {
            if (! config('opentelemetry.enabled', false)) {
                return;
            }

            $threshold = max(0.0, (float) config('opentelemetry.slow_query_threshold_ms', 50.0));
            $durationMs = max(0.0, (float) $query->time);

            if ($durationMs < $threshold) {
                return;
            }

            $context = app(TelemetrySpanContext::class);
            $endedAt = TelemetrySpanContext::nowUnixNano();
            $startedAt = max(0, $endedAt - (int) round($durationMs * 1_000_000));

            $context->addSpan([
                'name' => 'db.query',
                'kind' => 3,
                'span_id' => $context->newSpanId(),
                'parent_span_id' => $context->currentSpanId(),
                'start_time_unix_nano' => $startedAt,
                'end_time_unix_nano' => $endedAt,
                'attributes' => [
                    'db.system' => (string) $query->connection->getDriverName(),
                    'db.connection.name' => (string) $query->connectionName,
                    'db.statement' => TelemetryRedactor::sql((string) $query->sql),
                    'db.duration_ms' => round($durationMs, 3),
                ],
                'status' => ['code' => 1],
            ]);
        });

        Queue::after(static function (): void {
            app(TelemetrySpanContext::class)->reset();
        });

        Queue::failing(static function (): void {
            app(TelemetrySpanContext::class)->reset();
        });

        if (interface_exists(OperationTerminated::class)) {
            Event::listen(OperationTerminated::class, static function (): void {
                app(TelemetrySpanContext::class)->reset();
            });
        }
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(FcmAccessTokenProvider::class, GoogleServiceAccountTokenProvider::class);

        $this->app->scoped(DocumentNumberResolver::class);
        $this->app->scoped(TelemetrySpanContext::class);
        $this->app->scoped(OtlpJsonExporter::class);

        $this->registerModularTranslationLoader();

        $this->app->bind(WebhookDnsResolver::class, SystemWebhookDnsResolver::class);

        $this->app->singleton(LlmClient::class, function ($app): LlmClient {
            if ($app->environment('testing') || config('assistant.driver') === 'fake') {
                return new FakeLlmClient;
            }

            return $app->make(OpenAiCompatibleClient::class);
        });

        $this->app->bind(PushSender::class, function ($app): PushSender {
            return match (config('notifications.push.driver', 'log')) {
                'fcm' => $app->make(FcmPushSender::class),
                default => $app->make(LogPushSender::class),
            };
        });

        $this->registerExternalOpenApi();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureTrustedProxies();
        $this->bootRateLimiters();
        $this->bootSocialite();
        $this->bootPosTerminalTokenCleanup();
        $this->bootTelemetry();

        View::composer('app', function ($view) {
            try {
                $companyName = cache()->remember('app.company_name', 3600, function () {
                    return Setting::get('company_name') ?? config('app.name', 'Laravel');
                });
                $view->with('companyName', $companyName);
                $view->with('favicon', cache()->remember('app.favicon', 3600, function () {
                    $path = Setting::get('company_favicon_path');
                    $version = Setting::get('company_favicon_version');

                    return [
                        'url' => (is_string($path) && $path !== '')
                            ? BrandingStorage::url($path)
                            : null,
                        'version' => is_scalar($version) ? (string) $version : '0',
                    ];
                }));
            } catch (Throwable $e) {
                // Fallback to config if cache/database fails
                report($e); // Log the error for debugging
                $view->with('companyName', config('app.name', 'Laravel'));
                $view->with('favicon', ['url' => null, 'version' => '0']);
            }
        });

        $this->bootMailSettings();
        $this->enforceProductionDebugMode();
        $this->bootPasswordResetUrl();

        // Kolomnya bisa hilang atau muncul lagi di tengah migrate:fresh dan rollback.
        Event::listen(MigrationStarted::class, LogCompanyActivityAction::forgetColumn(...));
    }

    /**
     * HA multi-node (#1283): percayai header X-Forwarded-* hanya dari proxy/LB terkonfigurasi.
     * Dipasang di boot (setelah config termuat) agar tetap benar saat `config:cache` aktif.
     */
    protected function configureTrustedProxies(): void
    {
        $raw = config('app.trusted_proxies');
        $trustedProxies = is_string($raw) ? trim($raw) : '';

        if ($trustedProxies !== '') {
            TrustProxies::at($trustedProxies);
        }
    }

    /**
     * Additive: also reads `lang/{locale}/*.json` module files. The root
     * `lang/{locale}.json` keeps working exactly as before. Extending (not
     * rebinding) survives the framework's deferred TranslationServiceProvider.
     */
    protected function registerModularTranslationLoader(): void
    {
        $this->app->extend('translation.loader', function (Loader $loader, $app): Loader {
            $providerFile = (new ReflectionClass(TranslationServiceProvider::class))->getFileName();
            $frameworkLang = dirname((string) $providerFile) . '/lang';

            $modular = new ModularFileLoader($app['files'], [$frameworkLang, $app['path.lang']]);

            if ($loader instanceof FileLoader) {
                foreach ($loader->jsonPaths() as $jsonPath) {
                    $modular->addJsonPath($jsonPath);
                }

                foreach ($loader->namespaces() as $namespace => $hint) {
                    $modular->addNamespace($namespace, $hint);
                }
            }

            return $modular;
        });
    }

    /**
     * Point password reset emails at the SPA reset page.
     *
     * The framework default builds the link with route('password.reset'), which
     * no longer exists now that the frontend is a React SPA. Leaving it unset
     * makes /api/forgot-password fail with RouteNotFoundException.
     */
    protected function bootPasswordResetUrl(): void
    {
        ResetPassword::createUrlUsing(function (User $notifiable, string $token): string {
            $base = rtrim((string) config('app.frontend_url', config('app.url')), '/');

            return $base . '/reset-password?' . http_build_query([
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ]);
        });
    }

    /**
     * Register Socialite providers and rate limiters for social login.
     */
    protected function bootSocialite(): void
    {
        Socialite::extend('google', function () {
            return new GoogleProvider(
                request(),
                (string) config('services.google.client_id'),
                (string) config('services.google.client_secret'),
                (string) config('services.google.redirect')
            );
        });

        Socialite::extend('microsoft', function () {
            $provider = new MicrosoftProvider(
                request(),
                (string) config('services.microsoft.client_id'),
                (string) config('services.microsoft.client_secret'),
                (string) config('services.microsoft.redirect')
            );
            $config = new Config(
                (string) config('services.microsoft.client_id'),
                (string) config('services.microsoft.client_secret'),
                (string) config('services.microsoft.redirect'),
                [
                    'tenant' => (string) config('services.microsoft.tenant', 'common'),
                    'include_tenant_info' => true,
                ]
            );

            return $provider->setConfig($config);
        });

        $isTesting = app()->environment('testing') || config('app.disable_rate_limiting');
        foreach (['social-redirect' => 10, 'social-callback' => 30, 'social-exchange' => 20] as $name => $max) {
            $this->registerRateLimiter($name, $max, $isTesting);
        }
    }

    /**
     * Override mail configuration dynamically based on admin settings.
     */
    protected function bootMailSettings(): void
    {
        try {
            if (app()->runningInConsole() && ! app()->runningUnitTests()) {
                return;
            }

            $mailSettings = cache()->remember('app.mail_settings', 3600, function () {
                $keys = [
                    'mail_host',
                    'mail_port',
                    'mail_username',
                    'mail_password',
                    'mail_encryption',
                    'mail_from_address',
                    'mail_from_name',
                ];

                $settings = [];
                foreach ($keys as $key) {
                    $settings[$key] = Setting::get($key);
                }

                return array_filter($settings, fn ($value) => ! is_null($value) && $value !== '');
            });

            if (! empty($mailSettings) && ! $this->usesLoopbackMailHost($mailSettings)) {
                // Force default mailer to smtp to ensure database settings are used
                config(['mail.default' => 'smtp']);

                $this->applyMailSettings($mailSettings);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A loopback mail host is the seed placeholder, never a real mail server.
     *
     * The smtp settings row is created by migration with 127.0.0.1:2525 defaults and
     * is meant to be replaced by an admin. Until then, forcing the smtp mailer makes
     * every outgoing mail fail with a transport error, so the env mailer is kept.
     *
     * @param  array<string, mixed>  $mailSettings
     */
    protected function usesLoopbackMailHost(array $mailSettings): bool
    {
        $host = strtolower(trim((string) ($mailSettings['mail_host'] ?? '')));

        return in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
    }

    /**
     * Token Sanctum terikat terminal ikut dihapus saat terminal POS dihapus (T6C-POS-PR4, #1248);
     * setara `ON DELETE CASCADE` tanpa FK fisik agar rollback migrasi fondasi tetap mungkin.
     */
    protected function bootPosTerminalTokenCleanup(): void
    {
        PosTerminal::deleting(function (PosTerminal $terminal): void {
            PersonalAccessToken::query()->where('pos_terminal_id', $terminal->id)->delete();
        });
    }

    /**
     * Register optional OpenTelemetry middleware and runtime listeners.
     *
     * Middleware is always pushed but short-circuits immediately when disabled.
     * Runtime listeners (DB/Queue/Octane) are registered only when enabled so
     * disabled installs pay zero overhead.
     */
    protected function bootTelemetry(): void
    {
        $kernel = $this->app->make(HttpKernelContract::class);
        $kernel->pushMiddleware(OtlpRequestMiddleware::class);

        if (config('opentelemetry.enabled', false)) {
            self::registerRuntimeListeners();
        }
    }

    /**
     * Register rate limiters for imports and exports.
     */
    protected function bootRateLimiters(): void
    {
        $isTesting = app()->environment('testing') || config('app.disable_rate_limiting');

        $this->registerRateLimiter('imports', 10, $isTesting);
        $this->registerRateLimiter('exports', 10, $isTesting);
        $this->registerApiRateLimiter($isTesting);
        $this->registerRateLimiter('assistant', 6, $isTesting);
        $this->registerRateLimiter('assistant-stream', 120, $isTesting);
        $this->registerRateLimiter('pos-auth', 20, $isTesting);
        $this->registerRateLimiter('pos-bootstrap', 60, $isTesting);
        $this->registerRateLimiter('portal-auth', 20, $isTesting);
        $this->registerPaymentWebhookRateLimiter($isTesting);
        $this->registerOmnichannelWebhookRateLimiter($isTesting);
        $this->registerMarketplaceWebhookRateLimiter($isTesting);
        $this->registerSnapBiWebhookRateLimiter($isTesting);
        $this->registerBiometricIngestRateLimiter($isTesting);
    }

    /**
     * Default API limiter per user. The SPA loads many endpoints per page, so
     * 60/min is too low and causes 429s; default to 240/min (env-configurable).
     */
    protected function registerApiRateLimiter(bool $isTesting): void
    {
        $default = 240;
        $configured = (int) config('app.api_rate_limit_per_minute', $default);
        $maxPerMinute = $configured > 0 ? $configured : $default;

        $this->registerRateLimiter('api', $maxPerMinute, $isTesting);
    }

    /**
     * Ingest perangkat biometrik (T6D-PR7, #1397): 300/menit per kombinasi IP + token bearer (hash), terpisah
     * dari `throttle:api`. Kunci memakai hash token agar satu perangkat tidak menghabiskan kuota perangkat lain.
     */
    protected function registerBiometricIngestRateLimiter(bool $isTesting): void
    {
        RateLimiter::for('biometric-ingest', function (Request $request) use ($isTesting) {
            if ($isTesting) {
                return Limit::none();
            }

            return Limit::perMinute(300)->by($request->ip() . '|' . hash('sha256', (string) $request->bearerToken()));
        });
    }

    /**
     * Webhook payment gateway (T5B-PG-PR5): 120/menit per kombinasi IP + ULID konfigurasi, terpisah dari
     * `throttle:api` agar badai retry penyedia tidak menghabiskan kuota pengguna internal.
     */
    protected function registerPaymentWebhookRateLimiter(bool $isTesting): void
    {
        RateLimiter::for('payment-webhooks', function (Request $request) use ($isTesting) {
            if ($isTesting) {
                return Limit::none();
            }

            return Limit::perMinute(120)->by($request->ip() . '|' . strtolower((string) $request->route('configUlid')));
        });
    }

    /**
     * Webhook omnichannel (T6C-CRM-PR3, #1454): 120/menit per kombinasi IP + ULID kanal, terpisah dari
     * `throttle:api` agar badai retry penyedia tidak menghabiskan kuota pengguna internal.
     */
    protected function registerOmnichannelWebhookRateLimiter(bool $isTesting): void
    {
        RateLimiter::for('omnichannel-webhooks', function (Request $request) use ($isTesting) {
            if ($isTesting) {
                return Limit::none();
            }

            return Limit::perMinute(120)->by($request->ip() . '|' . strtolower((string) $request->route('channel')));
        });
    }

    /**
     * Webhook marketplace (T6C-MKT-PR2, #1461): 120/menit per kombinasi IP + ULID koneksi, terpisah dari
     * `throttle:api` agar badai retry penyedia tidak menghabiskan kuota pengguna internal.
     */
    protected function registerMarketplaceWebhookRateLimiter(bool $isTesting): void
    {
        RateLimiter::for('marketplace-webhooks', function (Request $request) use ($isTesting) {
            if ($isTesting) {
                return Limit::none();
            }

            return Limit::perMinute(120)->by($request->ip() . '|' . strtolower((string) $request->route('connection')));
        });
    }

    /**
     * Webhook SNAP BI (T7B2-PR3, #1622): 120/menit per kombinasi IP + ULID koneksi, terpisah dari
     * `throttle:api` agar badai retry bank tidak menghabiskan kuota pengguna internal.
     */
    protected function registerSnapBiWebhookRateLimiter(bool $isTesting): void
    {
        RateLimiter::for('snap-bi-webhooks', function (Request $request) use ($isTesting) {
            if ($isTesting) {
                return Limit::none();
            }

            $connection = $request->route('connection');
            $identifier = is_scalar($connection)
                ? (string) $connection
                : (is_object($connection) && method_exists($connection, 'getRouteKey') ? (string) $connection->getRouteKey() : '');

            return Limit::perMinute(120)->by($request->ip() . '|' . $identifier);
        });
    }

    /**
     * Register a single rate limiter by name.
     */
    protected function registerRateLimiter(string $name, int $maxPerMinute, bool $isTesting): void
    {
        RateLimiter::for($name, function (Request $request) use ($isTesting, $maxPerMinute) {
            if ($isTesting) {
                return Limit::none();
            }

            return Limit::perMinute($maxPerMinute)->by(
                optional($request->user())->id ?: $request->ip()
            );
        });
    }

    /**
     * Enforce APP_DEBUG=false in production environment.
     */
    protected function enforceProductionDebugMode(): void
    {
        if (app()->environment('production')) {
            config(['app.debug' => false]);
        }
    }

    /**
     * @param  array<string, mixed>  $mailSettings
     */
    protected function applyMailSettings(array $mailSettings): void
    {
        foreach ($this->mailSettingConfigMap() as $settingKey => $configKey) {
            if (! isset($mailSettings[$settingKey])) {
                continue;
            }

            config([$configKey => $mailSettings[$settingKey]]);
        }
    }

    /**
     * @return array<string, string>
     */
    protected function mailSettingConfigMap(): array
    {
        return [
            'mail_host' => 'mail.mailers.smtp.host',
            'mail_port' => 'mail.mailers.smtp.port',
            'mail_username' => 'mail.mailers.smtp.username',
            'mail_password' => 'mail.mailers.smtp.password',
            'mail_encryption' => 'mail.mailers.smtp.encryption',
            'mail_from_address' => 'mail.from.address',
            'mail_from_name' => 'mail.from.name',
        ];
    }

    /**
     * Kunci dokumentasi Scramble ke `/api/external/v1` saja (T7B1-PR1, #1579).
     *
     * Didaftarkan di register() agar `Scramble::ignoreDefaultRoutes()` sudah terbaca saat
     * ScrambleServiceProvider::bootingPackage() mendaftarkan route `/docs/api` bawaannya.
     * Endpoint spesifikasi yang sah adalah `GET /api/api-keys/openapi.json` (izin `api_key`).
     */
    private function registerExternalOpenApi(): void
    {
        Scramble::ignoreDefaultRoutes();
        Scramble::routes(fn (Route $route): bool => str_starts_with($route->uri(), 'api/external/v1/'));

        Scramble::afterOpenApiGenerated(function (OpenApi $openApi): void {
            $openApi->info->title = $this->externalOpenApiCompanyName();

            $openApi->secure(
                SecurityScheme::http('bearer', 'Scoped API Key')
                    ->as('bearerAuth')
                    ->setDescription('Scoped API key sent as `Authorization: Bearer erp_live_...`.'),
            );

            $openApi->secure(
                SecurityScheme::apiKey('header', 'X-API-Key')
                    ->as('apiKeyHeader')
                    ->setDescription('Scoped API key sent through the `X-API-Key` header.'),
            );
        });
    }

    private function externalOpenApiCompanyName(): string
    {
        try {
            $name = Setting::get('company_name');
        } catch (Throwable) {
            $name = null;
        }

        return is_string($name) && trim($name) !== ''
            ? $name
            : (string) config('app.name');
    }
}
