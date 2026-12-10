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
use Illuminate\Support\Facades\Cache;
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

    private const FINAL_EVENT_STATUSES = [
        PaymentWebhookEvent::STATUS_PROCESSED,
        PaymentWebhookEvent::STATUS_IGNORED_DUPLICATE,
        PaymentWebhookEvent::STATUS_QUARANTINED_PERIOD_CLOSED,
    ];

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

        // Blueprint §3.4: kunci atomik per event; bila sedang diproses permintaan lain, balas idempoten.
        $lock = Cache::lock("pg_wh_lock:{$config->id}:{$payload->providerEventId}", 60);

        if (! $lock->get()) {
            return $this->acknowledged();
        }

        try {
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
        } finally {
            $lock->release();
        }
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

        $base = fn () => PaymentIntent::query()
            ->where('company_id', $config->company_id)
            ->where('payment_gateway_config_id', $config->id);

        if ($reference !== null && $reference !== '') {
            $intent = $base()->where('merchant_reference', $reference)->first();

            // Referensi cocok tetapi ID penyedia bertentangan dengan yang tersimpan: jangan jatuh ke intent lain.
            if ($intent !== null
                && $providerId !== null && $providerId !== ''
                && $intent->provider_intent_id !== null && $intent->provider_intent_id !== ''
                && $intent->provider_intent_id !== $providerId) {
                return null;
            }

            return $intent;
        }

        return $base()->where('provider_intent_id', $providerId)->first();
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
            $current = PaymentWebhookEvent::query()
                ->where('payment_gateway_config_id', $config->id)
                ->where('provider_event_id', $payload->providerEventId)
                ->value('processing_status');

            // Event yang sudah final tidak boleh ditimpa menjadi failed_retryable.
            if (in_array($current, self::FINAL_EVENT_STATUSES, true)) {
                return;
            }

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
        $cidrs = $config->credentials_encrypted['allowed_cidrs'] ?? null;

        if ($cidrs === null || $cidrs === []) {
            return true;
        }

        // Fail-closed: IpUtils meng-cast prefix non-numerik menjadi /0 (izinkan semua), jadi validasi ketat dulu.
        if (! is_array($cidrs)) {
            return false;
        }

        foreach ($cidrs as $entry) {
            if (! $this->isValidCidrEntry($entry)) {
                return false;
            }
        }

        $ip = $request->ip();

        return is_string($ip) && IpUtils::checkIp($ip, array_values($cidrs));
    }

    private function isValidCidrEntry(mixed $entry): bool
    {
        if (! is_string($entry) || $entry === '') {
            return false;
        }

        if (! str_contains($entry, '/')) {
            return filter_var($entry, FILTER_VALIDATE_IP) !== false;
        }

        [$address, $bits] = explode('/', $entry, 2);

        if (preg_match('/\A\d{1,3}\z/', $bits) !== 1) {
            return false;
        }

        $maxBits = match (true) {
            filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false => 32,
            filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false => 128,
            default => 0,
        };

        return $maxBits > 0 && (int) $bits >= 1 && (int) $bits <= $maxBits;
    }

    private function isStale(Request $request): bool
    {
        foreach (self::TIMESTAMP_HEADERS as $header) {
            $value = $request->headers->get($header);

            if ($value === null || $value === '') {
                continue;
            }

            // Fail-closed: header timestamp yang dikirim tetapi bukan digit murni dianggap kedaluwarsa.
            if (preg_match('/\A\d{1,16}\z/', $value) !== 1) {
                return true;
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
