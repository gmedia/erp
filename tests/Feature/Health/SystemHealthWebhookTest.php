<?php

use App\Health\SystemHealthBackupFailureNotifier;
use App\Health\SystemHealthRunner;
use App\Health\SystemHealthSanitizer;
use App\Health\SystemHealthThresholds;
use App\Jobs\DispatchSystemHealthWebhookJob;
use App\Models\Setting;
use App\Notifications\GenericAppNotification;
use App\Services\Webhooks\BoundedWebhookResponseStream;
use App\Services\Webhooks\WebhookSigner;
use App\Services\Webhooks\WebhookUrlValidator;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;
use Spatie\Health\Facades\Health;
use Tests\Traits\WebhookTestSupport;

uses(RefreshDatabase::class)->group('system-health');

function shwHealthCheck(
    string $name,
    string $status,
    string $message = '',
    ?string $label = null,
): Check {
    return new class($name, $status, $message, $label) extends Check
    {
        public function __construct(
            private readonly string $checkName,
            private readonly string $checkStatus,
            private readonly string $checkMessage,
            private readonly ?string $checkLabel,
        ) {
            // Intentionally empty. Dependencies are assigned via constructor promotion.
        }

        public function getName(): string
        {
            return $this->checkName;
        }

        public function getLabel(): string
        {
            return $this->checkLabel ?? $this->checkName;
        }

        public function run(): Result
        {
            $result = Result::make()->shortSummary($this->checkStatus);
            $defaultMessage = match ($this->checkStatus) {
                'failed' => 'komponen gagal',
                'warning' => 'komponen perlu perhatian',
                default => 'komponen sehat',
            };
            $message = $this->checkMessage !== '' ? $this->checkMessage : $defaultMessage;

            return match ($this->checkStatus) {
                'failed' => $result->failed($message),
                'warning' => $result->warning($message),
                default => $result->ok($message),
            };
        }
    };
}

/**
 * @param  list<Check>  $checks
 */
function shwSetChecks(array $checks): void
{
    Health::clearChecks();
    Health::checks($checks);
}

function shwConfigureWebhook(
    string $url = 'https://hooks.example.com/hook',
    string $secret = 'whsec_system_health',
    int $timeout = 10,
): void {
    config([
        'system_health.alert_webhook_url' => $url,
        'system_health.alert_webhook_secret' => $secret,
        'system_health.alert_webhook_timeout_seconds' => $timeout,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function shwJob(array $overrides = []): DispatchSystemHealthWebhookJob
{
    $data = array_merge([
        'event' => DispatchSystemHealthWebhookJob::EVENT,
        'deliveryId' => '01J00000000000000000000000',
        'timestamp' => 1766224800,
        'check' => 'disk',
        'previousStatus' => 'ok',
        'currentStatus' => 'failed',
        'title' => 'Kesehatan sistem menurun: Disk',
        'message' => 'Pemakaian disk tinggi',
        'occurredAt' => '2026-12-20T10:00:00+00:00',
    ], $overrides);

    return new DispatchSystemHealthWebhookJob(
        event: (string) $data['event'],
        deliveryId: (string) $data['deliveryId'],
        timestamp: (int) $data['timestamp'],
        check: (string) $data['check'],
        previousStatus: $data['previousStatus'] === null ? null : (string) $data['previousStatus'],
        currentStatus: (string) $data['currentStatus'],
        title: (string) $data['title'],
        message: (string) $data['message'],
        occurredAt: (string) $data['occurredAt'],
    );
}

function shwRunJob(DispatchSystemHealthWebhookJob $job): void
{
    $job->handle(app(WebhookUrlValidator::class), app(WebhookSigner::class));
}

function shwCaptureException(callable $callback): Throwable
{
    try {
        $callback();
    } catch (Throwable $exception) {
        return $exception;
    }

    throw new RuntimeException('Expected an exception to be thrown.');
}

/**
 * @param  array<string, mixed>  $context
 * @return list<string>
 */
function shwSortedKeys(array $context): array
{
    $keys = array_keys($context);
    sort($keys);

    return $keys;
}

/**
 * @param  array<string, mixed>  $context
 */
function shwEncodedContext(array $context): string
{
    return (string) json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/**
 * @return Collection<int, DatabaseNotification>
 */
function shwInAppNotificationsFor(int $userId): Collection
{
    return DatabaseNotification::query()
        ->where('notifiable_id', $userId)
        ->get()
        ->filter(fn (DatabaseNotification $notification): bool => ($notification->data['channel'] ?? null) === null)
        ->values();
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-20 10:00:00');
    Mail::fake();
    WebhookTestSupport::fakeDns([
        'hooks.example.com' => ['93.184.216.34'],
        'alerts.example.com' => ['93.184.216.34'],
    ]);
    Http::preventStrayRequests();
    config([
        'webhooks.allow_insecure_http' => false,
        'system_health.alert_webhook_url' => '',
        'system_health.alert_webhook_secret' => '',
        'system_health.alert_webhook_timeout_seconds' => 10,
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
    Health::clearChecks();
});

it('is a fail-closed no-op when the webhook url or secret is empty', function (string $url, string $secret) {
    config([
        'system_health.alert_webhook_url' => $url,
        'system_health.alert_webhook_secret' => $secret,
    ]);
    Log::spy();
    Http::fake();

    shwRunJob(shwJob());

    Http::assertNothingSent();
    Log::shouldNotHaveReceived('warning');
})->with([
    'both empty' => ['', ''],
    'url without secret' => ['https://hooks.example.com/hook', ''],
    'secret without url' => ['', 'whsec_only_secret'],
]);

it('rejects an http webhook even when insecure http is enabled globally', function () {
    $url = 'http://hooks.example.com/hook?token=query-secret-123';
    $secret = 'whsec_scheme_secret';
    config([
        'webhooks.allow_insecure_http' => true,
        'system_health.alert_webhook_url' => $url,
        'system_health.alert_webhook_secret' => $secret,
    ]);
    Log::spy();
    Http::fake();

    shwRunJob(shwJob());

    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($secret) {
        $encoded = shwEncodedContext($context);

        return $message === 'System health webhook rejected.'
            && shwSortedKeys($context) === ['check', 'current_status', 'reason']
            && ($context['check'] ?? null) === 'disk'
            && ($context['current_status'] ?? null) === 'failed'
            && ($context['reason'] ?? null) === 'url_scheme_not_allowed'
            && ! str_contains($encoded, 'hooks.example.com')
            && ! str_contains($encoded, 'query-secret-123')
            && ! str_contains($encoded, $secret);
    });
});

it('rejects non-public or non-443 SSRF targets without sending HTTP', function (string $url, string $reason) {
    $secret = 'whsec_ssrf_secret';
    config([
        'system_health.alert_webhook_url' => $url,
        'system_health.alert_webhook_secret' => $secret,
    ]);
    Log::spy();
    Http::fake();

    shwRunJob(shwJob());

    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->once()->withArgs(
        function (string $message, array $context) use ($reason, $secret) {
            $encoded = shwEncodedContext($context);

            return $message === 'System health webhook rejected.'
                && shwSortedKeys($context) === ['check', 'current_status', 'reason']
                && ($context['reason'] ?? null) === $reason
                && ! str_contains($encoded, '127.0.0.1')
                && ! str_contains($encoded, '10.0.0.1')
                && ! str_contains($encoded, '169.254.169.254')
                && ! str_contains($encoded, 'hooks.example.com')
                && ! str_contains($encoded, '8443')
                && ! str_contains($encoded, 'query-secret-123')
                && ! str_contains($encoded, $secret);
        },
    );
})->with([
    'loopback' => ['https://127.0.0.1/hook?token=query-secret-123', 'webhook.url_ip_not_allowed'],
    'rfc1918' => ['https://10.0.0.1/hook', 'webhook.url_ip_not_allowed'],
    'metadata' => ['https://169.254.169.254/latest/meta-data', 'webhook.url_ip_not_allowed'],
    'non-443 port' => ['https://hooks.example.com:8443/hook', 'webhook.url_port_not_allowed'],
]);

it('delivers a signed compact payload over pinned public https', function () {
    $secret = 'whsec_system_health_secret';
    $url = 'https://hooks.example.com/hook?token=query-secret-123';
    shwConfigureWebhook($url, $secret, 30);

    $sentRequest = null;
    $capturedOptions = [];
    Http::fake(function (Request $request, array $options) use (&$sentRequest, &$capturedOptions) {
        $sentRequest = $request;
        $capturedOptions = $options;

        return Http::response('', 200);
    });

    $timestamp = Carbon::now()->getTimestamp();
    $occurredAt = Carbon::now()->toIso8601String();
    $job = shwJob([
        'timestamp' => $timestamp,
        'occurredAt' => $occurredAt,
    ]);

    shwRunJob($job);

    expect($sentRequest)->toBeInstanceOf(Request::class);
    if (! $sentRequest instanceof Request) {
        $this->fail('Expected webhook request was not sent.');
    }

    $body = $sentRequest->body();
    $payload = json_decode($body, true);
    $expectedSignature = 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);

    expect($sentRequest->method())->toBe('POST')
        ->and($sentRequest->url())->toBe($url)
        ->and($sentRequest->header('Content-Type')[0] ?? null)->toBe('application/json')
        ->and($sentRequest->header('X-ERP-Event')[0] ?? null)->toBe('system_health.status.changed')
        ->and($sentRequest->header('X-ERP-Delivery-Id')[0] ?? null)->toBe($job->deliveryId)
        ->and($sentRequest->header('X-ERP-Timestamp')[0] ?? null)->toBe((string) $timestamp)
        ->and($sentRequest->header('X-ERP-Signature')[0] ?? null)->toBe($expectedSignature);

    expect($payload)->toBe([
        'event' => 'system_health.status.changed',
        'delivery_id' => $job->deliveryId,
        'timestamp' => $timestamp,
        'check' => 'disk',
        'previous_status' => 'ok',
        'current_status' => 'failed',
        'title' => 'Kesehatan sistem menurun: Disk',
        'message' => 'Pemakaian disk tinggi',
        'occurred_at' => $occurredAt,
    ]);

    expect($capturedOptions['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['hooks.example.com:443:93.184.216.34'])
        ->and($capturedOptions['curl'][CURLOPT_PROTOCOLS] ?? null)->toBe(CURLPROTO_HTTPS)
        ->and($capturedOptions['curl'][CURLOPT_MAXREDIRS] ?? null)->toBe(0)
        ->and($capturedOptions['allow_redirects'] ?? null)->toBeFalse()
        ->and($capturedOptions['decode_content'] ?? null)->toBeFalse()
        ->and($capturedOptions['sink'] ?? null)->toBeInstanceOf(BoundedWebhookResponseStream::class)
        ->and($capturedOptions['connect_timeout'] ?? 99)->toBeLessThanOrEqual(5)
        ->and($capturedOptions['timeout'] ?? 99)->toBeLessThanOrEqual(10);
});

it('sanitizes alert text and never serializes the webhook url or secret into the job', function () {
    $user = createTestUserWithPermissions(['system_health']);
    Queue::fake();
    $secret = 'whsec_super_secret_value_123';
    $url = 'https://hooks.example.com/hook?token=query-secret-123';
    config([
        'system_health.alert_webhook_url' => $url,
        'system_health.alert_webhook_secret' => $secret,
    ]);

    $rawLabel = 'Disk DB_PASSWORD=label-secret /var/www/erp/.env 2001:db8::99';
    $rawMessage = 'Gagal DB_PASSWORD=msg-secret /var/www/erp/storage 2001:db8::1 ' . str_repeat('x', 600);
    shwSetChecks([shwHealthCheck('disk', 'failed', $rawMessage, $rawLabel)]);

    app(SystemHealthRunner::class)->run();

    $jobs = Queue::pushed(DispatchSystemHealthWebhookJob::class);
    expect($jobs)->toHaveCount(1);
    $job = $jobs->first();
    expect($job)->toBeInstanceOf(DispatchSystemHealthWebhookJob::class);
    if (! $job instanceof DispatchSystemHealthWebhookJob) {
        $this->fail('Expected a system health webhook job.');
    }

    $serialized = serialize($job);
    expect($serialized)->not->toContain($url)
        ->not->toContain($secret)
        ->not->toContain('query-secret-123')
        ->not->toContain('hooks.example.com');

    Http::fake(['https://hooks.example.com/*' => Http::response('', 200)]);
    shwRunJob($job);
    Http::assertSent(function (Request $request) use ($secret) {
        $body = $request->body();

        return ! str_contains($body, 'label-secret')
            && ! str_contains($body, 'msg-secret')
            && ! str_contains($body, '/var/www')
            && ! str_contains($body, '2001:db8::')
            && ! str_contains($body, $secret)
            && ! str_contains($body, 'query-secret-123');
    });

    expect($job->event)->toBe('system_health.status.changed')
        ->and($job->check)->toBe('disk')
        ->and($job->previousStatus)->toBeNull()
        ->and($job->currentStatus)->toBe('failed')
        ->and(mb_strlen($job->title))->toBeLessThanOrEqual(500)
        ->and(mb_strlen($job->message))->toBeLessThanOrEqual(500)
        ->and(mb_strlen(SystemHealthSanitizer::alertText(str_repeat('a', 600), 500)))
        ->toBeLessThanOrEqual(500);

    expect($job->title)
        ->not->toContain('label-secret')
        ->not->toContain('/var/www')
        ->not->toContain('2001:db8::99')
        ->toContain('[kredensial disembunyikan]')
        ->toContain('[path disembunyikan]')
        ->toContain('[alamat disembunyikan]');

    expect($job->message)
        ->not->toContain('msg-secret')
        ->not->toContain('/var/www')
        ->not->toContain('2001:db8::1')
        ->toContain('[kredensial disembunyikan]')
        ->toContain('[path disembunyikan]')
        ->toContain('[alamat disembunyikan]');

    expect(shwInAppNotificationsFor($user->id))->toHaveCount(1);
});

it('does not dispatch a webhook job when url or secret is missing', function (string $url, string $secret) {
    createTestUserWithPermissions(['system_health']);
    Queue::fake();
    config([
        'system_health.alert_webhook_url' => $url,
        'system_health.alert_webhook_secret' => $secret,
    ]);
    shwSetChecks([shwHealthCheck('disk', 'failed')]);

    app(SystemHealthRunner::class)->run();

    Queue::assertNotPushed(DispatchSystemHealthWebhookJob::class);
})->with([
    'both empty' => ['', ''],
    'url only' => ['https://hooks.example.com/hook', ''],
    'secret only' => ['', 'whsec_secret'],
]);

it('does not let webhook dispatch failure block in-app or email notifications', function () {
    $user = createTestUserWithPermissions(['system_health']);
    Setting::set(SystemHealthThresholds::ALERT_EMAIL, 'it-admin@example.com');
    Log::spy();
    config([
        'system_health.alert_webhook_url' => 'https://hooks.example.com/hook?token=query-secret-123',
        'system_health.alert_webhook_secret' => 'whsec_dispatch_secret',
    ]);

    app()->instance(BusDispatcher::class, new class implements BusDispatcher
    {
        public function dispatch($command)
        {
            throw new RuntimeException('queue down at https://hooks.example.com/hook?token=query-secret-123');
        }

        public function dispatchSync($command, $handler = null)
        {
            throw new RuntimeException('queue down');
        }

        public function dispatchNow($command, $handler = null)
        {
            throw new RuntimeException('queue down');
        }

        public function hasCommandHandler($command)
        {
            return false;
        }

        public function getCommandHandler($command)
        {
            return null;
        }

        public function pipeThrough(array $pipes)
        {
            return $this;
        }

        public function map(array $map)
        {
            return $this;
        }
    });

    shwSetChecks([shwHealthCheck('disk', 'failed')]);

    app(SystemHealthRunner::class)->run();

    expect(shwInAppNotificationsFor($user->id))->toHaveCount(1);
    Mail::assertQueued(GenericAppNotification::class, function ($mail) {
        return $mail->recipientEmail === 'it-admin@example.com';
    });

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) {
        $encoded = shwEncodedContext($context);

        return $message === 'System health webhook dispatch failed.'
            && shwSortedKeys($context) === ['check', 'current_status', 'exception']
            && ($context['check'] ?? null) === 'disk'
            && ($context['current_status'] ?? null) === 'failed'
            && ($context['exception'] ?? null) === RuntimeException::class
            && ! str_contains($encoded, 'hooks.example.com')
            && ! str_contains($encoded, 'query-secret-123')
            && ! str_contains($encoded, 'whsec_dispatch_secret');
    });
});

it('dispatches webhook jobs only on status transitions and uses the default queue', function () {
    createTestUserWithPermissions(['system_health']);
    Queue::fake();
    config([
        'system_health.alert_webhook_url' => 'https://hooks.example.com/hook',
        'system_health.alert_webhook_secret' => 'whsec_transition_secret',
    ]);

    shwSetChecks([shwHealthCheck('disk', 'failed')]);
    app(SystemHealthRunner::class)->run();
    app(SystemHealthRunner::class)->run();
    app(SystemHealthRunner::class)->run();

    Queue::assertPushed(DispatchSystemHealthWebhookJob::class, 1);
    Queue::assertPushedOn('default', DispatchSystemHealthWebhookJob::class);
    Queue::assertPushed(DispatchSystemHealthWebhookJob::class, function (DispatchSystemHealthWebhookJob $job) {
        return $job->previousStatus === null
            && $job->currentStatus === 'failed'
            && $job->queue === 'default'
            && $job->tries === 3
            && $job->backoff === [30, 120]
            && $job->afterCommit === true;
    });

    shwSetChecks([shwHealthCheck('disk', 'ok')]);
    app(SystemHealthRunner::class)->run();
    app(SystemHealthRunner::class)->run();

    Queue::assertPushed(DispatchSystemHealthWebhookJob::class, 2);
    Queue::assertPushed(DispatchSystemHealthWebhookJob::class, function (DispatchSystemHealthWebhookJob $job) {
        return $job->previousStatus === 'failed' && $job->currentStatus === 'ok';
    });
});

it('logs a sanitized warning and does not retry on 4xx responses', function () {
    $url = 'https://hooks.example.com/hook?token=query-secret-123';
    $secret = 'whsec_client_secret';
    shwConfigureWebhook($url, $secret);
    Log::spy();
    Http::fake([
        'https://hooks.example.com/*' => Http::response('response-body-marker secret', 422),
    ]);

    shwRunJob(shwJob());

    Http::assertSentCount(1);
    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($secret) {
        $encoded = shwEncodedContext($context);

        return $message === 'System health webhook delivery failed.'
            && shwSortedKeys($context) === ['check', 'current_status', 'http_status', 'reason']
            && ($context['http_status'] ?? null) === 422
            && ($context['reason'] ?? null) === 'http_client_error'
            && ! str_contains($encoded, 'hooks.example.com')
            && ! str_contains($encoded, 'query-secret-123')
            && ! str_contains($encoded, 'response-body-marker')
            && ! str_contains($encoded, $secret);
    });
});

it('throws a sanitized runtime exception on 5xx without leaking url secret or response body', function () {
    $url = 'https://hooks.example.com/hook?token=query-secret-123';
    $secret = 'whsec_server_secret';
    shwConfigureWebhook($url, $secret);
    Log::spy();
    Http::fake([
        'https://hooks.example.com/*' => Http::response(
            'response-body-marker https://hooks.example.com/hook?token=query-secret-123 ' . $secret,
            503,
        ),
    ]);

    $exception = shwCaptureException(fn () => shwRunJob(shwJob()));

    expect($exception)->toBeInstanceOf(RuntimeException::class)
        ->and($exception->getMessage())->toBe('system_health_webhook_delivery_failed:http_server_error')
        ->and($exception->getMessage())->not->toContain('hooks.example.com')
        ->and($exception->getMessage())->not->toContain('query-secret-123')
        ->and($exception->getMessage())->not->toContain($secret)
        ->and($exception->getMessage())->not->toContain('response-body-marker');

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($secret) {
        $encoded = shwEncodedContext($context);

        return $message === 'System health webhook delivery failed.'
            && shwSortedKeys($context) === ['check', 'current_status', 'http_status', 'reason']
            && ($context['http_status'] ?? null) === 503
            && ($context['reason'] ?? null) === 'http_server_error'
            && ! str_contains($encoded, 'hooks.example.com')
            && ! str_contains($encoded, 'query-secret-123')
            && ! str_contains($encoded, 'response-body-marker')
            && ! str_contains($encoded, $secret);
    });
});

it('throws a sanitized runtime exception on connection failures', function () {
    $url = 'https://hooks.example.com/hook?token=query-secret-123';
    $secret = 'whsec_connection_secret';
    shwConfigureWebhook($url, $secret);
    Log::spy();
    Http::fake(function () {
        throw new ConnectionException('cURL error 6 for https://hooks.example.com/hook?token=query-secret-123');
    });

    $exception = shwCaptureException(fn () => shwRunJob(shwJob()));

    expect($exception)->toBeInstanceOf(RuntimeException::class)
        ->and($exception->getMessage())->toBe(
            'system_health_webhook_delivery_failed:connection_error:ConnectionException',
        )
        ->and($exception->getMessage())->not->toContain('hooks.example.com')
        ->and($exception->getMessage())->not->toContain('query-secret-123')
        ->and($exception->getMessage())->not->toContain($secret);

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($secret) {
        $encoded = shwEncodedContext($context);

        return $message === 'System health webhook delivery failed.'
            && shwSortedKeys($context) === ['check', 'current_status', 'reason']
            && ($context['reason'] ?? null) === 'connection_error:ConnectionException'
            && ! str_contains($encoded, 'hooks.example.com')
            && ! str_contains($encoded, 'query-secret-123')
            && ! str_contains($encoded, $secret);
    });
});

it('dispatches a backup failure webhook job without serializing the url or secret', function () {
    Queue::fake();
    $secret = 'whsec_backup_failure_secret';
    $url = 'https://hooks.example.com/hook?token=query-secret-123';
    config([
        'system_health.alert_webhook_url' => $url,
        'system_health.alert_webhook_secret' => $secret,
    ]);

    app(SystemHealthBackupFailureNotifier::class)->notify(
        new BackupHasFailed(new RuntimeException('mysqldump -p rahasia /var/www/erp/.env')),
    );

    $jobs = Queue::pushed(DispatchSystemHealthWebhookJob::class);
    expect($jobs)->toHaveCount(1);
    $job = $jobs->first();
    expect($job)->toBeInstanceOf(DispatchSystemHealthWebhookJob::class);
    if (! $job instanceof DispatchSystemHealthWebhookJob) {
        $this->fail('Expected a backup failure webhook job.');
    }

    expect($job->event)->toBe('system_health.backup.failed')
        ->and($job->check)->toBe('backup')
        ->and($job->previousStatus)->toBeNull()
        ->and($job->currentStatus)->toBe('failed')
        ->and($job->queue)->toBe('default')
        ->and($job->afterCommit)->toBeTrue()
        ->and($job->title)->toBe('Backup gagal')
        ->and($job->message)->toBe(
            'Backup database terjadwal gagal (RuntimeException). Periksa Kesehatan Sistem.',
        );

    $serialized = serialize($job);
    expect($serialized)->not->toContain($url)
        ->not->toContain($secret)
        ->not->toContain('query-secret-123')
        ->not->toContain('hooks.example.com')
        ->not->toContain('rahasia')
        ->not->toContain('/var/www');
});

it('does not dispatch a backup webhook job when url or secret is empty', function (string $url, string $secret) {
    Queue::fake();
    config([
        'system_health.alert_webhook_url' => $url,
        'system_health.alert_webhook_secret' => $secret,
    ]);

    app(SystemHealthBackupFailureNotifier::class)->notify(
        new BackupHasFailed(new RuntimeException('dump gagal')),
    );

    Queue::assertNotPushed(DispatchSystemHealthWebhookJob::class);
})->with([
    'both empty' => ['', ''],
    'url only' => ['https://hooks.example.com/hook', ''],
    'secret only' => ['', 'whsec_secret'],
]);

it('does not let backup webhook dispatch failure block in-app or email notifications', function () {
    $user = createTestUserWithPermissions(['system_health']);
    Setting::set(SystemHealthThresholds::ALERT_EMAIL, 'it-admin@example.com');
    Log::spy();
    config([
        'system_health.alert_webhook_url' => 'https://hooks.example.com/hook?token=query-secret-123',
        'system_health.alert_webhook_secret' => 'whsec_backup_dispatch_secret',
    ]);

    app()->instance(BusDispatcher::class, new class implements BusDispatcher
    {
        public function dispatch($command)
        {
            throw new RuntimeException('queue down at https://hooks.example.com/hook?token=query-secret-123');
        }

        public function dispatchSync($command, $handler = null)
        {
            throw new RuntimeException('queue down');
        }

        public function dispatchNow($command, $handler = null)
        {
            throw new RuntimeException('queue down');
        }

        public function hasCommandHandler($command)
        {
            return false;
        }

        public function getCommandHandler($command)
        {
            return null;
        }

        public function pipeThrough(array $pipes)
        {
            return $this;
        }

        public function map(array $map)
        {
            return $this;
        }
    });

    app(SystemHealthBackupFailureNotifier::class)->notify(
        new BackupHasFailed(new RuntimeException('dump gagal')),
    );

    expect(shwInAppNotificationsFor($user->id))->toHaveCount(1);
    Mail::assertQueued(GenericAppNotification::class, function ($mail) {
        return $mail->eventKey === 'system_health.backup.failed'
            && $mail->recipientEmail === 'it-admin@example.com';
    });

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) {
        $encoded = shwEncodedContext($context);

        return $message === 'System health webhook dispatch failed.'
            && shwSortedKeys($context) === ['check', 'current_status', 'exception']
            && ($context['check'] ?? null) === 'backup'
            && ($context['current_status'] ?? null) === 'failed'
            && ($context['exception'] ?? null) === RuntimeException::class
            && ! str_contains($encoded, 'hooks.example.com')
            && ! str_contains($encoded, 'query-secret-123')
            && ! str_contains($encoded, 'whsec_backup_dispatch_secret');
    });
});

it('delivers a backup failure webhook with the backup event and valid signature', function () {
    $secret = 'whsec_backup_delivery_secret';
    shwConfigureWebhook('https://hooks.example.com/hook', $secret, 30);
    Queue::fake();

    app(SystemHealthBackupFailureNotifier::class)->notify(
        new BackupHasFailed(new RuntimeException('dump gagal')),
    );

    $jobs = Queue::pushed(DispatchSystemHealthWebhookJob::class);
    expect($jobs)->toHaveCount(1);
    $job = $jobs->first();
    expect($job)->toBeInstanceOf(DispatchSystemHealthWebhookJob::class);
    if (! $job instanceof DispatchSystemHealthWebhookJob) {
        $this->fail('Expected a backup failure webhook job.');
    }

    $sentRequest = null;
    Http::fake(function (Request $request) use (&$sentRequest) {
        $sentRequest = $request;

        return Http::response('', 200);
    });

    shwRunJob($job);

    expect($sentRequest)->toBeInstanceOf(Request::class);
    if (! $sentRequest instanceof Request) {
        $this->fail('Expected backup failure webhook request was not sent.');
    }

    $body = $sentRequest->body();
    $payload = json_decode($body, true);
    $signedPayload = $job->timestamp . '.' . $body;
    $expectedSignature = 't=' . $job->timestamp . ',v1=' . hash_hmac('sha256', $signedPayload, $secret);

    expect($sentRequest->method())->toBe('POST')
        ->and($sentRequest->url())->toBe('https://hooks.example.com/hook')
        ->and($sentRequest->header('X-ERP-Event')[0] ?? null)->toBe('system_health.backup.failed')
        ->and($sentRequest->header('X-ERP-Delivery-Id')[0] ?? null)->toBe($job->deliveryId)
        ->and($sentRequest->header('X-ERP-Timestamp')[0] ?? null)->toBe((string) $job->timestamp)
        ->and($sentRequest->header('X-ERP-Signature')[0] ?? null)->toBe($expectedSignature);

    expect($payload)->toBe([
        'event' => 'system_health.backup.failed',
        'delivery_id' => $job->deliveryId,
        'timestamp' => $job->timestamp,
        'check' => 'backup',
        'previous_status' => null,
        'current_status' => 'failed',
        'title' => 'Backup gagal',
        'message' => 'Backup database terjadwal gagal (RuntimeException). Periksa Kesehatan Sistem.',
        'occurred_at' => $job->occurredAt,
    ]);
});
