<?php

use App\Providers\AppServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

uses()->group('auth');

function issue1515RegisterApiLimiter(bool $isTesting): void
{
    $provider = new class(app()) extends AppServiceProvider
    {
        public function registerApiLimiterForTest(bool $isTesting): void
        {
            $this->registerApiRateLimiter($isTesting);
        }
    };

    $provider->registerApiLimiterForTest($isTesting);
}

function issue1515UserRequest(): Request
{
    $request = Request::create('/api/me', 'GET');
    $request->setUserResolver(static fn () => new class
    {
        public int $id = 42;
    });

    return $request;
}

test('api limiter defaults to 240 requests per minute per user', function () {
    config(['app.api_rate_limit_per_minute' => null]);

    issue1515RegisterApiLimiter(false);
    $limiter = RateLimiter::limiter('api');

    expect($limiter)->toBeCallable();

    $limit = $limiter(issue1515UserRequest());

    expect($limit)->toBeInstanceOf(Limit::class)
        ->and($limit->maxAttempts)->toBe(240)
        ->and($limit->decaySeconds)->toBe(60)
        ->and($limit->key)->toBe(42);
});

test('api limiter can be configured via app.api_rate_limit_per_minute', function () {
    config(['app.api_rate_limit_per_minute' => 360]);

    issue1515RegisterApiLimiter(false);
    $limiter = RateLimiter::limiter('api');

    $limit = $limiter(issue1515UserRequest());

    expect($limit)->toBeInstanceOf(Limit::class)
        ->and($limit->maxAttempts)->toBe(360)
        ->and($limit->decaySeconds)->toBe(60);
});

test('api limiter stays unlimited in testing environment', function () {
    config(['app.api_rate_limit_per_minute' => 360]);

    issue1515RegisterApiLimiter(true);
    $limiter = RateLimiter::limiter('api');

    expect($limiter(issue1515UserRequest()))->toBeInstanceOf(Unlimited::class);
});

test('api throttle 429 response includes Retry-After header', function () {
    RateLimiter::for('api', fn (Request $request) => Limit::perMinute(1)->by($request->ip()));
    RateLimiter::clear('127.0.0.1');

    $this->getJson('/api/locale/translations')->assertOk();

    $blocked = $this->getJson('/api/locale/translations')->assertStatus(429);

    expect((int) $blocked->headers->get('Retry-After'))->toBeGreaterThan(0);

    RateLimiter::clear('127.0.0.1');
});
