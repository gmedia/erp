<?php

namespace App\Jobs;

use App\Exceptions\ApiErrorException;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\ValidatedWebhookTarget;
use App\Services\Webhooks\WebhookPayloadSerializer;
use App\Services\Webhooks\WebhookSigner;
use App\Services\Webhooks\WebhookUrlValidator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Satu percobaan pengiriman webhook (T4E-PR2, #1091). SATU-SATUNYA tempat HTTP keluar webhook terjadi.
 *
 * - Dijalankan di antrean (`config('webhooks.queue')`) setelah commit; tidak pernah di request web / transaksi DB.
 * - Sebelum tiap percobaan URL divalidasi ulang (anti DNS rebinding) dan IP tervalidasi di-pin lewat
 *   `CURLOPT_RESOLVE`; redirect tidak diikuti; timeout <= 10 detik.
 * - 2xx -> delivered; selain itu attempts+1: < max -> failed + jadwal ulang sesuai backoff, >= max -> dead_letter.
 * - Circuit breaker: kegagalan beruntun endpoint >= ambang -> endpoint dinonaktifkan otomatis.
 */
class DispatchWebhookDeliveryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /**
     * @param  int|null  $expectedRetryAt  timestamp `next_retry_at` yang dijadwalkan job tertunda ini; bila baris
     *                                     sudah berubah (replay/dispatch lain) job basi menjadi no-op.
     */
    public function __construct(public readonly int $deliveryId, public readonly ?int $expectedRetryAt = null)
    {
        $this->onQueue((string) config('webhooks.queue', 'default'));
        $this->afterCommit();
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('webhook-delivery:' . $this->deliveryId))->dontRelease()->expireAfter(60)];
    }

    public function handle(WebhookUrlValidator $validator, WebhookPayloadSerializer $serializer, WebhookSigner $signer): void
    {
        $delivery = WebhookDelivery::query()->with('endpoint')->find($this->deliveryId);

        if ($delivery === null
            || in_array($delivery->status, [WebhookDelivery::STATUS_DELIVERED, WebhookDelivery::STATUS_DEAD_LETTER], true)) {
            return;
        }

        if ($this->expectedRetryAt !== null
            && ($delivery->status !== WebhookDelivery::STATUS_FAILED
                || $delivery->next_retry_at?->getTimestamp() !== $this->expectedRetryAt)) {
            return;
        }

        $endpoint = $delivery->endpoint;

        if (! $endpoint->is_active) {
            // Endpoint dinonaktifkan (manual / circuit breaker): tidak dikirim, dapat di-replay setelah diaktifkan.
            $delivery->update([
                'status' => WebhookDelivery::STATUS_FAILED,
                'error_message' => 'endpoint_inactive',
                'next_retry_at' => null,
            ]);

            return;
        }

        try {
            $target = $validator->validate($endpoint->url);
        } catch (ApiErrorException $exception) {
            $this->recordFailure($delivery, $endpoint, null, null, $exception->errorCode);

            return;
        }

        $timestamp = now()->getTimestamp();
        $body = $serializer->body($serializer->envelope(
            $delivery->event,
            $delivery->ulid,
            (int) $delivery->company_id,
            // Saring ulang lewat daftar putih: payload tersimpan tidak pernah dipercaya apa adanya.
            $serializer->data($delivery->event, $delivery->payload['data'] ?? []),
            $timestamp,
        ));

        try {
            $response = $this->send($target, $signer->headers($endpoint, $delivery->event, $delivery->ulid, $timestamp, $body), $body);
        } catch (ConnectionException $exception) {
            $this->recordFailure($delivery, $endpoint, null, null, 'connection_error: ' . $exception->getMessage());

            return;
        } catch (Throwable $exception) {
            $this->recordFailure($delivery, $endpoint, null, null, class_basename($exception) . ': ' . $exception->getMessage());

            return;
        }

        $status = $response->status();
        $responseBody = $this->readBoundedBody($response);

        if ($response->successful()) {
            $this->recordSuccess($delivery, $endpoint, $status, $responseBody);

            return;
        }

        $this->recordFailure($delivery, $endpoint, $status, $responseBody, 'http_' . $status);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function send(ValidatedWebhookTarget $target, array $headers, string $body): Response
    {
        $timeout = min(10, max(1, (int) config('webhooks.timeout_seconds', 10)));

        $curlOptions = [
            CURLOPT_PROTOCOLS => $target->scheme === 'https' ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
            CURLOPT_MAXREDIRS => 0,
        ];

        // Host literal IP tidak butuh pin DNS (dan entri RESOLVE untuk `[v6]` tidak pernah cocok).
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
                'stream' => true,
                'decode_content' => false,
                'curl' => $curlOptions,
            ])
            ->post($target->url);
    }

    /**
     * Baca paling banyak batas tersimpan (+ margin pemotongan UTF-8) dari stream: body respons tak berbatas
     * tidak pernah dimuat penuh ke memori.
     */
    private function readBoundedBody(Response $response): string
    {
        $stream = $response->toPsrResponse()->getBody();

        try {
            $raw = $stream->read(WebhookDelivery::RESPONSE_BODY_LIMIT + 4);
        } finally {
            $stream->close();
        }

        return $this->truncate($raw);
    }

    private function recordSuccess(WebhookDelivery $delivery, WebhookEndpoint $endpoint, int $status, string $responseBody): void
    {
        $delivery->update([
            'status' => WebhookDelivery::STATUS_DELIVERED,
            'attempts' => $delivery->attempts + 1,
            'http_status' => $status,
            'response_body' => $responseBody,
            'error_message' => null,
            'next_retry_at' => null,
            'delivered_at' => now(),
        ]);

        WebhookEndpoint::query()->whereKey($endpoint->id)->update([
            'consecutive_failures' => 0,
            'last_delivered_at' => now(),
        ]);
    }

    private function recordFailure(WebhookDelivery $delivery, WebhookEndpoint $endpoint, ?int $status, ?string $responseBody, string $error): void
    {
        $attempts = $delivery->attempts + 1;
        $deadLetter = $attempts >= (int) config('webhooks.max_attempts', 5);

        /** @var list<int> $backoff */
        $backoff = array_values(config('webhooks.backoff_seconds', [60, 300, 900, 3600, 14400]));
        $delay = $backoff[min($attempts, count($backoff)) - 1] ?? 60;
        $retryAt = now()->addSeconds($delay);

        $delivery->update([
            'status' => $deadLetter ? WebhookDelivery::STATUS_DEAD_LETTER : WebhookDelivery::STATUS_FAILED,
            'attempts' => $attempts,
            'http_status' => $status,
            'response_body' => $responseBody,
            'error_message' => mb_substr($error, 0, 500),
            'next_retry_at' => $deadLetter ? null : $retryAt,
        ]);

        $tripped = $this->tripCircuitBreaker($endpoint);

        if ($tripped && ! $deadLetter) {
            // Endpoint baru dinonaktifkan: tidak ada retry tertunda; error asli (mis. http_500) tetap tercatat.
            $delivery->update(['next_retry_at' => null]);

            return;
        }

        if (! $deadLetter) {
            static::dispatch($delivery->id, $retryAt->getTimestamp())->delay($retryAt);
        }
    }

    /**
     * Penambahan atomik + penonaktifan bersyarat dalam satu UPDATE agar aman dari balapan antar worker.
     *
     * @return bool true bila endpoint baru saja dinonaktifkan oleh pemanggilan ini
     */
    private function tripCircuitBreaker(WebhookEndpoint $endpoint): bool
    {
        $threshold = (int) config('webhooks.circuit_breaker_threshold', 20);

        WebhookEndpoint::query()->whereKey($endpoint->id)->increment('consecutive_failures');

        return WebhookEndpoint::query()
            ->whereKey($endpoint->id)
            ->where('is_active', true)
            ->where('consecutive_failures', '>=', $threshold)
            ->update([
                'is_active' => false,
                'disabled_at' => now(),
                'disabled_reason' => 'circuit_breaker_threshold_reached',
            ]) > 0;
    }

    private function truncate(string $body): string
    {
        $clean = mb_convert_encoding($body, 'UTF-8', 'UTF-8');

        return mb_strcut($clean, 0, WebhookDelivery::RESPONSE_BODY_LIMIT, 'UTF-8');
    }
}
