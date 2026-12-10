<?php

declare(strict_types=1);

namespace App\Http\Controllers\PaymentGateway;

use App\Actions\PaymentGateway\SettlePaymentIntentAction;
use App\Actions\SecurityLogs\RecordSecurityLogAction;
use App\DTOs\PaymentGateway\VerifiedWebhookPayload;
use App\Exceptions\PaymentGateway\WebhookSignatureException;
use App\Http\Controllers\Controller;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\PaymentWebhookEvent;
use App\Models\SecurityLog;
use App\Services\PaymentGateway\PaymentGatewayManager;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Endpoint callback penyedia pembayaran: `POST /api/webhooks/payment-gateways/{driver}/{configUlid}`
 * (T5B-PG-PR5, #1210). Tanpa sesi: `company_id` hanya diturunkan dari baris `PaymentGatewayConfig`
 * aktif ber-ULID tersebut. Kegagalan verifikasi dijawab 401 generik tanpa membocorkan alasan.
 */
class PaymentGatewayWebhookController extends Controller
{
    /** Batas selisih jam (detik) bila penyedia menyertakan header timestamp. */
    private const MAX_TIMESTAMP_SKEW_SECONDS = 300;

    private const TIMESTAMP_HEADERS = ['webhook-timestamp', 'x-timestamp'];

    private const SENSITIVE_HEADERS = ['authorization', 'proxy-authorization', 'cookie', 'set-cookie', 'x-callback-token', 'x-api-key'];

    public function __construct(
        private readonly PaymentGatewayManager $manager,
        private readonly SettlePaymentIntentAction $settle,
        private readonly RecordSecurityLogAction $recordSecurityLog,
    ) {}

    public function __invoke(Request $request, string $driver, string $configUlid): JsonResponse
    {
        $config = PaymentGatewayConfig::query()
            ->where('ulid', strtolower($configUlid))
            ->where('driver', $driver)
            ->where('is_active', true)
            ->first();

        if ($config === null) {
            throw new NotFoundHttpException;
        }

        if (! $this->ipAllowed($request, $config)) {
            $this->recordRejection($request, $config, 'ip_not_allowed');

            return response()->json(['message' => 'Forbidden.'], 403);
        }

        try {
            $payload = $this->manager->forConfig($config)->verifyAndParseWebhook($config, $request);

            if ($this->isStale($request)) {
                throw WebhookSignatureException::invalid('Webhook timestamp outside the allowed window.');
            }
        } catch (WebhookSignatureException $e) {
            $this->recordRejection($request, $config, 'signature_invalid');

            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $existing = PaymentWebhookEvent::query()
            ->where('payment_gateway_config_id', $config->id)
            ->where('provider_event_id', $payload->providerEventId)
            ->first();

        if ($existing !== null && $existing->processing_status !== PaymentWebhookEvent::STATUS_FAILED_RETRYABLE) {
            return $this->acknowledged();
        }

        try {
            TransactionRetrier::run(fn () => $this->process($request, $config, $payload, $existing));
        } catch (Throwable $e) {
            report($e);
            $this->recordFailure($request, $config, $payload, $e);

            return response()->json(['message' => 'Webhook processing failed.'], 500);
        }

        return $this->acknowledged();
    }

    private function process(Request $request, PaymentGatewayConfig $config, VerifiedWebhookPayload $payload, ?PaymentWebhookEvent $existing): void
    {
        $event = $existing ?? $this->insertEvent($request, $config, $payload);

        // Dibuat paralel oleh permintaan lain yang sama (unique index): biarkan pemenangnya memproses.
        if ($event === null) {
            return;
        }

        $intent = $this->findIntent($config, $payload);

        if ($intent === null) {
            $event->forceFill([
                'processing_status' => PaymentWebhookEvent::STATUS_FAILED_RETRYABLE,
                'error_message' => 'payment_intent_not_found',
                'processed_at' => now(),
            ])->save();

            return;
        }

        $this->settle->execute(
            $intent->id,
            $payload->status,
            $payload->paidGrossAmount,
            $payload->gatewayFeeAmount,
            $payload->paidAt,
            $event->id,
        );
    }

    private function insertEvent(Request $request, PaymentGatewayConfig $config, VerifiedWebhookPayload $payload): ?PaymentWebhookEvent
    {
        try {
            return PaymentWebhookEvent::query()->create([
                'company_id' => $config->company_id,
                'payment_gateway_config_id' => $config->id,
                'driver' => $config->driver,
                'provider_event_id' => $payload->providerEventId,
                'payload_sha256' => hash('sha256', $request->getContent()),
                'signature_verified' => true,
                'processing_status' => PaymentWebhookEvent::STATUS_RECEIVED,
                'headers_redacted' => $this->redactedHeaders($request),
                'raw_payload' => $payload->rawPayload,
                'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private function findIntent(PaymentGatewayConfig $config, VerifiedWebhookPayload $payload): ?PaymentIntent
    {
        $reference = $payload->merchantReference;
        $providerId = $payload->providerIntentId;

        if (($reference === null || $reference === '') && ($providerId === null || $providerId === '')) {
            return null;
        }

        return PaymentIntent::query()
            ->where('company_id', $config->company_id)
            ->where('payment_gateway_config_id', $config->id)
            ->where(function ($query) use ($reference, $providerId): void {
                if ($reference !== null && $reference !== '') {
                    $query->orWhere('merchant_reference', $reference);
                }
                if ($providerId !== null && $providerId !== '') {
                    $query->orWhere('provider_intent_id', $providerId);
                }
            })
            ->first();
    }

    private function recordRejection(Request $request, PaymentGatewayConfig $config, string $reason): void
    {
        // Payload penolak tidak disimpan (dikendalikan penyerang); hanya sidik jari dan ukuran.
        PaymentWebhookEvent::query()->create([
            'company_id' => $config->company_id,
            'payment_gateway_config_id' => $config->id,
            'driver' => $config->driver,
            'provider_event_id' => 'rejected:' . strtolower((string) Str::ulid()),
            'payload_sha256' => hash('sha256', $request->getContent()),
            'signature_verified' => false,
            'processing_status' => PaymentWebhookEvent::STATUS_REJECTED_SIGNATURE,
            'headers_redacted' => $this->redactedHeaders($request),
            'raw_payload' => ['rejected' => true, 'content_length' => strlen($request->getContent())],
            'error_message' => $reason,
            'received_at' => now(),
        ]);

        $this->recordSecurityLog->execute(
            SecurityLog::EVENT_PAYMENT_WEBHOOK_REJECTED,
            metadata: ['driver' => $config->driver, 'config_ulid' => $config->ulid, 'reason' => $reason],
            request: $request,
        );
    }

    private function recordFailure(Request $request, PaymentGatewayConfig $config, VerifiedWebhookPayload $payload, Throwable $e): void
    {
        try {
            PaymentWebhookEvent::query()->updateOrCreate(
                ['payment_gateway_config_id' => $config->id, 'provider_event_id' => $payload->providerEventId],
                [
                    'company_id' => $config->company_id,
                    'driver' => $config->driver,
                    'payload_sha256' => hash('sha256', $request->getContent()),
                    'signature_verified' => true,
                    'processing_status' => PaymentWebhookEvent::STATUS_FAILED_RETRYABLE,
                    'headers_redacted' => $this->redactedHeaders($request),
                    'raw_payload' => $payload->rawPayload,
                    'error_message' => Str::limit($e::class . ': ' . $e->getMessage(), 1000, ''),
                    'received_at' => now(),
                ],
            );
        } catch (Throwable $logFailure) {
            Log::warning('payment_gateway.webhook_failure_not_recorded', ['message' => $logFailure->getMessage()]);
        }
    }

    private function ipAllowed(Request $request, PaymentGatewayConfig $config): bool
    {
        $cidrs = $config->credentials_encrypted['allowed_cidrs'] ?? [];

        if (! is_array($cidrs) || $cidrs === []) {
            return true;
        }

        $ip = $request->ip();

        return is_string($ip) && IpUtils::checkIp($ip, array_values(array_filter($cidrs, 'is_string')));
    }

    private function isStale(Request $request): bool
    {
        foreach (self::TIMESTAMP_HEADERS as $header) {
            $value = $request->headers->get($header);

            if (! is_string($value) || ! ctype_digit($value)) {
                continue;
            }

            $seconds = (int) $value;
            // Nilai milidetik (13 digit) dinormalisasi ke detik.
            $seconds = $seconds > 99_999_999_999 ? intdiv($seconds, 1000) : $seconds;

            return abs(now()->getTimestamp() - $seconds) > self::MAX_TIMESTAMP_SKEW_SECONDS;
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private function redactedHeaders(Request $request): array
    {
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            $key = strtolower((string) $name);
            $sensitive = in_array($key, self::SENSITIVE_HEADERS, true)
                || str_contains($key, 'signature')
                || str_contains($key, 'token')
                || str_contains($key, 'secret');

            $headers[$key] = $sensitive ? '[REDACTED]' : Str::limit(implode(', ', array_map('strval', $values)), 500, '');
        }

        return $headers;
    }

    private function acknowledged(): JsonResponse
    {
        return response()->json(['status' => 'ok']);
    }
}
