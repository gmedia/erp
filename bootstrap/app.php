<?php

use App\Http\Middleware\AuthenticateBiometricDevice;
use App\Http\Middleware\AuthenticateScopedApiKey;
use App\Http\Middleware\CheckAnyPermission;
use App\Http\Middleware\CheckEntityStatePermission;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\ContentSecurityPolicy;
use App\Http\Middleware\EnsureExternalApiIdempotency;
use App\Http\Middleware\EnsureIdempotentMutation;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\ResolveCompanyContext;
use App\Http\Middleware\SetLocaleMiddleware;
use App\Support\Database\TransactionRetrier;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    // App\Providers\EventServiceProvider registers every listener. Discovery would register them again.
    ->withEvents(discover: false)
    ->withMiddleware(function (Middleware $middleware) {
        // This is a JSON API + SPA with no named login route. Returning null
        // lets unauthenticated API requests raise AuthenticationException
        // instead of redirecting to a route that does not exist.
        Authenticate::redirectUsing(fn () => null);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', 'locale']);

        $middleware->web(append: [
            SetLocaleMiddleware::class,
            HandleAppearance::class,
            AddLinkHeadersForPreloadedAssets::class,
            ContentSecurityPolicy::class,
        ]);

        $middleware->api(prepend: [
            SetLocaleMiddleware::class,
        ]);

        $middleware->api(append: [
            ThrottleRequests::class . ':api',
            ResolveCompanyContext::class,
        ]);

        $middleware->alias([
            'api.key' => AuthenticateScopedApiKey::class,
            'external.idempotent' => EnsureExternalApiIdempotency::class,
            'biometric.device' => AuthenticateBiometricDevice::class,
            'idempotent' => EnsureIdempotentMutation::class,
            'permission' => CheckPermission::class,
            'permission-any' => CheckAnyPermission::class,
            'entity-state-permission' => CheckEntityStatePermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*'));

        // Galat konkurensi yang lolos dari TransactionRetrier (jalur DB::transaction biasa)
        // dijawab 409 i18n. Laporan (report) tetap dijalankan oleh handler default.
        $exceptions->render(function (QueryException $exception, Request $request) {
            if (! $request->expectsJson() || ! TransactionRetrier::isRetryable($exception)) {
                return null;
            }

            return response()->json(['message' => __('concurrency.conflict')], 409);
        });

        Integration::handles($exceptions);
    })->create();
