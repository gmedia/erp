<?php

use App\Providers\AppServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\RateLimiter;

uses()->group('marketplace');

describe('Rate limiter webhook marketplace', function () {
    it('mendaftarkan limit 120 per menit per IP dan ULID koneksi serta none saat testing', function () {
        $provider = new class(app()) extends AppServiceProvider
        {
            public function registerMarketplaceWebhookLimiter(bool $isTesting): void
            {
                $this->registerMarketplaceWebhookRateLimiter($isTesting);
            }
        };

        $request = Request::create('/api/webhooks/marketplace/01ABC', 'POST', server: ['REMOTE_ADDR' => '10.0.0.1']);
        $route = new Route(['POST'], '/api/webhooks/marketplace/{connection}', static fn () => null);
        $route->bind($request);
        $route->setParameter('connection', '01ABC');
        $request->setRouteResolver(static fn () => $route);

        $provider->registerMarketplaceWebhookLimiter(true);
        $unlimited = RateLimiter::limiter('marketplace-webhooks');

        expect($unlimited)->not->toBeNull()
            ->and($unlimited($request))->toBeInstanceOf(Unlimited::class);

        $provider->registerMarketplaceWebhookLimiter(false);
        $limited = RateLimiter::limiter('marketplace-webhooks');
        $limit = $limited($request);

        expect($limit)->toBeInstanceOf(Limit::class)
            ->and($limit->maxAttempts)->toBe(120)
            ->and($limit->decaySeconds)->toBe(60)
            ->and($limit->key)->toBe('10.0.0.1|01abc');
    });
});
