<?php

use App\Exceptions\ApiErrorException;
use App\Health\Checks\AppVersionCheck;
use App\Providers\AppServiceProvider;
use App\Services\ApOcr\OnPremiseEndpointUrlGuard;
use App\Support\Telemetry\OtlpJsonExporter;
use App\Support\Telemetry\TelemetryRedactor;
use App\Support\Telemetry\TelemetrySpanContext;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Laravel\Octane\Events\RequestTerminated;
use Spatie\Health\Checks\Result;
use Spatie\Health\Enums\Status;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class)->group('telemetry');

beforeEach(function (): void {
    config([
        'opentelemetry.enabled' => false,
        'opentelemetry.endpoint' => '',
        'opentelemetry.allow_cloud' => false,
        'opentelemetry.headers' => '',
        'opentelemetry.connect_timeout_seconds' => 0.5,
        'opentelemetry.timeout_seconds' => 1.5,
        'opentelemetry.max_spans_per_batch' => 128,
        'opentelemetry.slow_query_threshold_ms' => 50.0,
        'opentelemetry.service_name' => 'erp-test',
        'opentelemetry.environment' => 'testing',
    ]);

    Cache::flush();
    app(TelemetrySpanContext::class)->reset();
    Http::preventStrayRequests();
});

function telemetryDecodeCapturedBody(string $body): array
{
    $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

    return is_array($decoded) ? $decoded : [];
}

/**
 * @param  array<int, array{key: string, value: array<string, mixed>}>  $attributes
 * @return array<string, array<string, mixed>>
 */
function telemetryAttributes(array $attributes): array
{
    $mapped = [];

    foreach ($attributes as $attribute) {
        if (isset($attribute['key'], $attribute['value']) && is_array($attribute['value'])) {
            $mapped[(string) $attribute['key']] = $attribute['value'];
        }
    }

    return $mapped;
}

function telemetryQueryListenerCount(): int
{
    return collect(Event::getRawListeners()[QueryExecuted::class] ?? [])
        ->filter(function (mixed $listener): bool {
            if ($listener instanceof Closure) {
                $file = (new ReflectionFunction($listener))->getFileName();

                return is_string($file) && str_contains(str_replace('\\', '/', $file), 'app/Providers/AppServiceProvider.php');
            }

            if (is_array($listener) && isset($listener[0]) && is_object($listener[0])) {
                $file = (new ReflectionClass($listener[0]))->getFileName();

                return is_string($file) && str_contains(str_replace('\\', '/', $file), 'app/Providers/AppServiceProvider.php');
            }

            return false;
        })
        ->count();
}

test('disabled mode makes zero HTTP calls, adds no traceparent, and registers no DB listeners', function () {
    $before = telemetryQueryListenerCount();

    expect(config('opentelemetry.enabled'))->toBeFalse()
        ->and($before)->toBe(0);

    Http::fake();

    $response = $this->get('/up');

    $response->assertOk();
    expect($response->headers->has('traceparent'))->toBeFalse()
        ->and(telemetryQueryListenerCount())->toBe($before)
        ->and(app(TelemetrySpanContext::class)->spans())->toBe([]);

    Http::assertNothingSent();
});

test('valid W3C traceparent is preserved as parent and exported to traces with pinned DNS options', function () {
    config([
        'opentelemetry.enabled' => true,
        'opentelemetry.endpoint' => 'http://127.0.0.1:4318',
        'opentelemetry.connect_timeout_seconds' => 5,
        'opentelemetry.timeout_seconds' => 30,
    ]);

    $captured = [];

    Http::fake(function (HttpRequest $request, array $options) use (&$captured): mixed {
        $captured = [
            'url' => $request->url(),
            'method' => $request->method(),
            'options' => $options,
            'body' => $request->body(),
        ];

        return Http::response('', 200);
    });

    $inbound = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
    $response = $this->withHeaders(['traceparent' => $inbound])->get('/up');

    $response->assertOk();

    $responseTraceparent = (string) $response->headers->get('traceparent');

    expect($responseTraceparent)->toMatch('/\A00-4bf92f3577b34da6a3ce929d0e0e4736-[0-9a-f]{16}-01\z/')
        ->and($responseTraceparent)->not->toContain('00f067aa0ba902b7');

    expect($captured)->not->toBeEmpty()
        ->and($captured['url'])->toBe('http://127.0.0.1:4318/v1/traces')
        ->and($captured['method'])->toBe('POST')
        ->and($captured['options']['allow_redirects'])->toBeFalse()
        ->and($captured['options']['curl'][CURLOPT_RESOLVE])->toBe(['127.0.0.1:4318:127.0.0.1'])
        ->and($captured['options']['curl'][CURLOPT_MAXREDIRS])->toBe(0)
        ->and($captured['options']['connect_timeout'])->toBeLessThanOrEqual(0.5)
        ->and($captured['options']['timeout'])->toBeLessThanOrEqual(1.5);

    $payload = telemetryDecodeCapturedBody($captured['body']);
    $spans = $payload['resourceSpans'][0]['scopeSpans'][0]['spans'] ?? [];

    expect($spans)->toHaveCount(1);

    $span = $spans[0];
    $attributes = telemetryAttributes($span['attributes'] ?? []);

    expect($span['traceId'])->toBe('4bf92f3577b34da6a3ce929d0e0e4736')
        ->and($span['parentSpanId'])->toBe('00f067aa0ba902b7')
        ->and($span['spanId'])->toMatch('/\A[0-9a-f]{16}\z/')
        ->and($span['kind'])->toBe(2)
        ->and($span['startTimeUnixNano'])->toBeString()
        ->and($span['endTimeUnixNano'])->toBeString()
        ->and($attributes['http.request.method']['stringValue'])->toBe('GET')
        ->and($attributes['url.path']['stringValue'])->toBe('/up')
        ->and($attributes['http.response.status_code']['intValue'])->toBe('200');

    $resourceAttributes = telemetryAttributes($payload['resourceSpans'][0]['resource']['attributes'] ?? []);

    expect($resourceAttributes['service.name']['stringValue'])->toBe('erp-test')
        ->and($resourceAttributes['deployment.environment']['stringValue'])->toBe('testing');
});

test('malformed or all-zero traceparent is rejected and replaced with fresh valid ids', function (string $inbound) {
    config([
        'opentelemetry.enabled' => true,
        'opentelemetry.endpoint' => 'http://127.0.0.1:4318',
    ]);

    $captured = [];

    Http::fake(function (HttpRequest $request) use (&$captured): mixed {
        $captured['body'] = $request->body();

        return Http::response('', 200);
    });

    $response = $this->withHeaders(['traceparent' => $inbound])->get('/up');

    $response->assertOk();

    $responseTraceparent = (string) $response->headers->get('traceparent');

    expect($responseTraceparent)->toMatch('/\A00-[0-9a-f]{32}-[0-9a-f]{16}-01\z/')
        ->and($responseTraceparent)->not->toContain('00000000000000000000000000000000');

    $payload = telemetryDecodeCapturedBody($captured['body']);
    $span = $payload['resourceSpans'][0]['scopeSpans'][0]['spans'][0] ?? [];

    expect($span['traceId'])->toMatch('/\A[0-9a-f]{32}\z/')
        ->and($span['traceId'])->not->toBe('00000000000000000000000000000000')
        ->and($span)->not->toHaveKey('parentSpanId')
        ->and($responseTraceparent)->toStartWith('00-' . $span['traceId'] . '-');
})->with([
    'all zero' => '00-00000000000000000000000000000000-0000000000000000-01',
    'malformed' => 'not-a-traceparent',
    'wrong version' => '01-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
]);

test('exported spans strip query strings and redact sensitive headers', function () {
    config([
        'opentelemetry.enabled' => true,
        'opentelemetry.endpoint' => 'http://127.0.0.1:4318',
    ]);

    $captured = [];

    Http::fake(function (HttpRequest $request) use (&$captured): mixed {
        $captured['body'] = $request->body();

        return Http::response('', 200);
    });

    $response = $this->withHeaders([
        'Authorization' => 'Bearer super-secret-bearer',
        'Cookie' => 'session=super-secret-cookie',
        'X-Api-Key' => 'super-secret-api-key',
        'X-Request-Id' => 'req-safe-123',
    ])->get('/up?token=super-secret-query#frag');

    $response->assertOk();

    expect($captured['body'])
        ->not->toContain('super-secret-bearer')
        ->not->toContain('super-secret-cookie')
        ->not->toContain('super-secret-api-key')
        ->not->toContain('super-secret-query');

    $payload = telemetryDecodeCapturedBody($captured['body']);
    $span = $payload['resourceSpans'][0]['scopeSpans'][0]['spans'][0] ?? [];
    $attributes = telemetryAttributes($span['attributes'] ?? []);

    expect($attributes['url.path']['stringValue'])->toBe('/up')
        ->and($attributes['http.request.header.authorization']['stringValue'])->toBe('[REDACTED]')
        ->and($attributes['http.request.header.cookie']['stringValue'])->toBe('[REDACTED]')
        ->and($attributes['http.request.header.x-api-key']['stringValue'])->toBe('[REDACTED]')
        ->and($attributes['http.request.header.x-request-id']['stringValue'])->toBe('req-safe-123');
});

test('TelemetryRedactor strips urls, redacts headers, sanitizes sql, and masks otlp headers', function () {
    expect(TelemetryRedactor::url('https://host/api/invoices?token=secret#frag'))->toBe('https://host/api/invoices')
        ->and(TelemetryRedactor::url('/api/invoices?token=secret'))->toBe('/api/invoices');

    $headers = TelemetryRedactor::headers([
        'Authorization' => ['Bearer abc'],
        'Cookie' => ['session=xyz'],
        'X-Api-Key' => ['key-123'],
        'X-Custom-Secret' => ['hidden'],
        'Content-Type' => ['application/json'],
    ]);

    expect($headers['authorization'])->toBe('[REDACTED]')
        ->and($headers['cookie'])->toBe('[REDACTED]')
        ->and($headers['x-api-key'])->toBe('[REDACTED]')
        ->and($headers['x-custom-secret'])->toBe('[REDACTED]')
        ->and($headers['content-type'])->toBe('application/json');

    expect(TelemetryRedactor::sql("SELECT  *  FROM invoices /* secret */ WHERE id = ? -- trailing\n"))
        ->toBe('SELECT * FROM invoices WHERE id = ?');

    expect(TelemetryRedactor::maskOtlpHeaders('Authorization=Bearer secret, X-Tenant=acme'))
        ->toBe('Authorization=[REDACTED], X-Tenant=[REDACTED]')
        ->and(TelemetryRedactor::parseHeaders('Authorization=Bearer secret, X-Tenant=acme'))
        ->toBe(['Authorization' => 'Bearer secret', 'X-Tenant' => 'acme']);
});

test('slow database queries are recorded as spans without bindings', function () {
    config([
        'opentelemetry.enabled' => true,
        'opentelemetry.endpoint' => 'http://127.0.0.1:4318',
        'opentelemetry.slow_query_threshold_ms' => 0.0,
    ]);

    AppServiceProvider::registerRuntimeListeners();

    expect(telemetryQueryListenerCount())->toBe(1);

    Route::post('/_telemetry/slow-query', function () {
        DB::select('select ? as marker /* comment */', ['super-secret-binding-value']);

        return response()->json(['ok' => true]);
    });

    $captured = [];

    Http::fake(function (HttpRequest $request) use (&$captured): mixed {
        $captured = [
            'body' => $request->body(),
            'url' => $request->url(),
        ];

        return Http::response('', 200);
    });

    $this->postJson('/_telemetry/slow-query')->assertOk();

    expect($captured['url'])->toBe('http://127.0.0.1:4318/v1/traces')
        ->and($captured['body'])->not->toContain('super-secret-binding-value')
        ->and($captured['body'])->not->toContain('bindings');

    $payload = telemetryDecodeCapturedBody($captured['body']);
    $spans = $payload['resourceSpans'][0]['scopeSpans'][0]['spans'] ?? [];
    $dbSpans = collect($spans)
        ->filter(fn (array $span): bool => ($span['name'] ?? '') === 'db.query')
        ->values();

    $markerSpan = $dbSpans->first(function (array $span): bool {
        $attributes = telemetryAttributes($span['attributes'] ?? []);

        return str_contains((string) ($attributes['db.statement']['stringValue'] ?? ''), 'select ? as marker');
    });

    expect($markerSpan)->not->toBeNull();

    $dbAttributes = telemetryAttributes($markerSpan['attributes'] ?? []);

    expect($dbAttributes['db.statement']['stringValue'])->not->toContain('comment')
        ->and($dbAttributes)->toHaveKey('db.system');
});

test('span buffer caps at 128 spans and reset clears state for the next request', function () {
    config(['opentelemetry.max_spans_per_batch' => 500]);

    $context = app(TelemetrySpanContext::class);
    $context->reset();

    for ($i = 0; $i < 200; $i++) {
        $context->addSpan([
            'name' => 'child.' . $i,
            'span_id' => sprintf('%016x', $i + 1),
            'start_time_unix_nano' => 1,
            'end_time_unix_nano' => 2,
            'attributes' => ['index' => $i],
        ]);
    }

    expect($context->spans())->toHaveCount(128)
        ->and($context->droppedSpanCount())->toBe(72);

    $payload = app(OtlpJsonExporter::class)->buildTracePayload($context->spans(), $context->currentTraceId());

    expect($payload['resourceSpans'][0]['scopeSpans'][0]['spans'] ?? [])->toHaveCount(128);

    $context->reset();

    expect($context->spans())->toBe([])
        ->and($context->droppedSpanCount())->toBe(0)
        ->and($context->currentTraceId())->toBeNull()
        ->and($context->traceparent())->toBeNull();
});

test('queue and octane termination listeners reset the span context', function () {
    config(['opentelemetry.enabled' => true]);

    AppServiceProvider::registerRuntimeListeners();

    $context = app(TelemetrySpanContext::class);
    $context->beginRequest(null);
    $context->addSpan(['name' => 'job']);

    expect($context->spans())->toHaveCount(1);

    Event::dispatch(new JobProcessed('sync', Mockery::mock(Job::class)));

    expect($context->spans())->toBe([]);

    $context->beginRequest(null);
    $context->addSpan(['name' => 'failed-job']);

    Event::dispatch(new JobFailed('sync', Mockery::mock(Job::class), new RuntimeException('failed')));

    expect($context->spans())->toBe([]);

    $context->beginRequest(null);
    $context->addSpan(['name' => 'octane']);

    Event::dispatch(new RequestTerminated(app(), app(), Request::create('/up', 'GET'), new Response('ok')));

    expect(app(TelemetrySpanContext::class)->spans())->toBe([]);
});

test('metadata endpoint is blocked by the guard without failing the business request', function () {
    config([
        'opentelemetry.enabled' => true,
        'opentelemetry.endpoint' => 'http://169.254.169.254/latest/meta-data',
        'opentelemetry.allow_cloud' => false,
    ]);

    Log::spy();
    Http::fake();

    $response = $this->get('/up');

    $response->assertOk();
    expect($response->headers->has('traceparent'))->toBeTrue();

    Http::assertNothingSent();

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context): bool {
        return $message === 'opentelemetry.export_failed'
            && ($context['exception'] ?? null) === ApiErrorException::class;
    });
});

test('exporter logs warnings at most once per 60 seconds and returns false on collector failure', function () {
    config([
        'opentelemetry.enabled' => true,
        'opentelemetry.endpoint' => 'http://127.0.0.1:4318',
    ]);

    Log::spy();
    Http::fake(['*' => Http::response('collector down', 503)]);

    $exporter = app(OtlpJsonExporter::class);
    $context = app(TelemetrySpanContext::class);
    $context->beginRequest(null);
    $context->addSpan([
        'name' => 'test',
        'span_id' => '1234567890abcdef',
        'start_time_unix_nano' => 1,
        'end_time_unix_nano' => 2,
    ]);

    expect($exporter->exportTrace($context))->toBeFalse()
        ->and($exporter->exportTrace($context))->toBeFalse();

    Log::shouldHaveReceived('warning')->once();
    expect(Cache::get('otel:exporter:warn_throttle'))->toBe(1);
});

test('collector transport failure never fails the business request and redacts logs', function () {
    config([
        'opentelemetry.enabled' => true,
        'opentelemetry.endpoint' => 'http://127.0.0.1:4318',
    ]);

    Log::spy();
    Http::fake(function (): never {
        throw new RuntimeException('collector timeout at http://127.0.0.1:4318/v1/traces?token=super-secret-token');
    });

    $response = $this->get('/up');

    $response->assertOk();
    expect($response->headers->has('traceparent'))->toBeTrue();

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context): bool {
        $encoded = json_encode($context) ?: '';

        return $message === 'opentelemetry.export_failed'
            && ! str_contains($encoded, 'super-secret-token');
    });
});

test('health check results are exported as OTLP resourceMetrics to metrics endpoint', function () {
    config([
        'opentelemetry.enabled' => true,
        'opentelemetry.endpoint' => 'http://127.0.0.1:4318',
    ]);

    $captured = [];

    Http::fake(function (HttpRequest $request, array $options) use (&$captured): mixed {
        $captured = [
            'url' => $request->url(),
            'options' => $options,
            'body' => $request->body(),
        ];

        return Http::response('', 200);
    });

    $check = (new AppVersionCheck)->name('version');
    $results = collect([
        (new Result(Status::ok()))->check($check)->shortSummary('ok')->endedAt(now()),
        (new Result(Status::failed()))->check($check)->shortSummary('failed')->endedAt(now()),
    ]);

    expect(app(OtlpJsonExporter::class)->exportHealthMetrics($results))->toBeTrue();

    expect($captured['url'])->toBe('http://127.0.0.1:4318/v1/metrics')
        ->and($captured['options']['allow_redirects'])->toBeFalse()
        ->and($captured['options']['curl'][CURLOPT_RESOLVE])->toBe(['127.0.0.1:4318:127.0.0.1']);

    $payload = telemetryDecodeCapturedBody($captured['body']);
    $dataPoints = $payload['resourceMetrics'][0]['scopeMetrics'][0]['metrics'][0]['gauge']['dataPoints'] ?? [];

    expect($dataPoints)->toHaveCount(2)
        ->and($dataPoints[0]['asInt'])->toBe('0')
        ->and($dataPoints[1]['asInt'])->toBe('2');

    $firstAttributes = telemetryAttributes($dataPoints[0]['attributes'] ?? []);

    expect($firstAttributes['health.check.name']['stringValue'])->toBe('version')
        ->and($firstAttributes['health.check.status']['stringValue'])->toBe('ok');
});

test('guard validates endpoint with a clean path suffix and rejects unsafe suffixes', function () {
    $guard = new OnPremiseEndpointUrlGuard(
        static fn (string $host): array => $host === 'collector.onprem.test' ? ['10.0.0.5'] : [],
    );

    $target = $guard->validateEndpoint('http://collector.onprem.test:4318/', false, '/v1/traces');

    expect($target['url'])->toBe('http://collector.onprem.test:4318/v1/traces')
        ->and($target['resolved_ip'])->toBe('10.0.0.5')
        ->and($target['allow_redirects'])->toBeFalse()
        ->and($target['curl'][CURLOPT_RESOLVE])->toBe(['collector.onprem.test:4318:10.0.0.5']);

    expect(fn () => $guard->validateEndpoint('http://127.0.0.1:4318', false, '/v1/traces?x=1'))
        ->toThrow(ApiErrorException::class);
});
