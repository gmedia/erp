<?php

namespace App\Jobs;

use App\Exceptions\ApiErrorException;
use App\Health\SystemHealthSanitizer;
use App\Services\Webhooks\BoundedWebhookResponseStream;
use App\Services\Webhooks\ValidatedWebhookTarget;
use App\Services\Webhooks\WebhookSigner;
use App\Services\Webhooks\WebhookUrlValidator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Mengirim peringatan transisi status kesehatan sistem ke webhook HTTPS eksternal.
 *
 * URL dan secret dibaca dari config saat handle() sehingga tidak pernah ikut terserialisasi
 * ke payload job. Validasi SSRF memakai WebhookUrlValidator dan skema HTTPS ditegakkan ulang
 * agar `webhooks.allow_insecure_http` tidak dapat menurunkan keamanan peringatan kesehatan.
 */
class DispatchSystemHealthWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const EVENT = 'system_health.status.changed';

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(
        public readonly string $event,
        public readonly string $deliveryId,
        public readonly int $timestamp,
        public readonly string $check,
        public readonly ?string $previousStatus,
        public readonly string $currentStatus,
        public readonly string $title,
        public readonly string $message,
        public readonly string $occurredAt,
    ) {
        $this->onQueue('default');
        $this->afterCommit();
    }

    public function handle(WebhookUrlValidator $validator, WebhookSigner $signer): void
    {
        $url = trim((string) config('system_health.alert_webhook_url', ''));
        $secret = trim((string) config('system_health.alert_webhook_secret', ''));

        if ($url === '' || $secret === '') {
            return;
        }

        try {
            $target = $validator->validate($url);
        } catch (ApiErrorException $exception) {
            $this->logRejected($exception->errorCode);

            return;
        } catch (Throwable $exception) {
            $this->logRejected(class_basename($exception));

            return;
        }

        if ($target->scheme !== 'https') {
            $this->logRejected('url_scheme_not_allowed');

            return;
        }

        $body = $this->payloadJson();
        $headers = $this->headers($signer, $secret, $body);
        $sink = new BoundedWebhookResponseStream;

        try {
            $response = $this->send($target, $headers, $body, $sink);
        } catch (ConnectionException $exception) {
            throw $this->retryableFailure(null, 'connection_error:' . class_basename($exception));
        } catch (Throwable $exception) {
            throw $this->retryableFailure(null, class_basename($exception));
        }

        $status = $response->status();

        if ($response->successful()) {
            return;
        }

        if ($response->serverError()) {
            throw $this->retryableFailure($status, 'http_server_error');
        }

        $reason = $response->clientError() ? 'http_client_error' : 'http_status_not_successful';
        $this->logFailure($status, $reason);
    }

    private function payloadJson(): string
    {
        $payload = [
            'event' => $this->event,
            'delivery_id' => $this->deliveryId,
            'timestamp' => $this->timestamp,
            'check' => $this->check,
            'previous_status' => $this->previousStatus,
            'current_status' => $this->currentStatus,
            'title' => $this->title,
            'message' => $this->message,
            'occurred_at' => $this->occurredAt,
        ];

        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, string>
     */
    private function headers(WebhookSigner $signer, string $secret, string $body): array
    {
        $signature = $signer->sign($secret, $this->timestamp, $body);

        return [
            'Content-Type' => 'application/json',
            'X-ERP-Event' => $this->event,
            'X-ERP-Delivery-Id' => $this->deliveryId,
            'X-ERP-Timestamp' => (string) $this->timestamp,
            'X-ERP-Signature' => 't=' . $this->timestamp . ',v1=' . $signature,
        ];
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function send(
        ValidatedWebhookTarget $target,
        array $headers,
        string $body,
        BoundedWebhookResponseStream $sink,
    ): Response {
        $timeout = min(10, max(1, (int) config('system_health.alert_webhook_timeout_seconds', 10)));

        $curlOptions = [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_MAXREDIRS => 0,
        ];

        $resolveEntry = $target->curlResolveEntry();

        if ($resolveEntry !== null) {
            $curlOptions[CURLOPT_RESOLVE] = [$resolveEntry];
        }

        return Http::withHeaders($headers)
            ->withBody($body, 'application/json')
            ->timeout($timeout)
            ->connectTimeout(min(5, $timeout))
            ->withOptions([
                'allow_redirects' => false,
                'sink' => $sink,
                'decode_content' => false,
                'curl' => $curlOptions,
            ])
            ->post($target->url);
    }

    private function logRejected(string $reason): void
    {
        Log::warning('System health webhook rejected.', [
            'check' => $this->check,
            'current_status' => $this->currentStatus,
            'reason' => $this->safeReason($reason),
        ]);
    }

    private function logFailure(?int $httpStatus, string $reason): void
    {
        $context = [
            'check' => $this->check,
            'current_status' => $this->currentStatus,
        ];

        if ($httpStatus !== null) {
            $context['http_status'] = $httpStatus;
        }

        $context['reason'] = $this->safeReason($reason);
        Log::warning('System health webhook delivery failed.', $context);
    }

    private function retryableFailure(?int $httpStatus, string $reason): RuntimeException
    {
        $safeReason = $this->safeReason($reason);
        $this->logFailure($httpStatus, $safeReason);

        return new RuntimeException('system_health_webhook_delivery_failed:' . $safeReason);
    }

    private function safeReason(string $reason): string
    {
        $clean = SystemHealthSanitizer::alertText($reason, 200);

        return $clean === '' ? 'unknown' : $clean;
    }
}
