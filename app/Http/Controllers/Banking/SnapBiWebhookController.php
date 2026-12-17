<?php

declare(strict_types=1);

namespace App\Http\Controllers\Banking;

use App\Actions\PaymentGateway\SettlePaymentIntentAction;
use App\DTOs\PaymentGateway\GatewayStatusInquiryResult;
use App\Http\Controllers\Controller;
use App\Models\PaymentIntent;
use App\Models\SnapBiConnection;
use App\Models\SnapBiWebhookEvent;
use App\Services\Banking\SnapBi\SnapBiSignatureService;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Webhook pembayaran VA SNAP BI (T7B2-PR3, #1622): `POST /api/webhooks/snap-bi/{connection:ulid}/va-payment`.
 *
 * Tanpa sesi: koneksi aktif ber-ULID menentukan perusahaan; tanda tangan diverifikasi
 * kriptografis (RSA atau HMAC) atas body mentah termampatkan. Replay dijawab 200 idempoten.
 * Hanya intent terbuka yang cocok yang diselesaikan lewat SettlePaymentIntentAction; event
 * tanpa padanan dicatat `processed_unmatched` tanpa jurnal GL.
 */
class SnapBiWebhookController extends Controller
{
    public const ACK_CODE = '2005500';

    private const EXTERNAL_ID_PATTERN = '/\A\d{1,36}\z/';

    /** @var list<string> */
    private const MATCHABLE_INTENT_STATUSES = [
        PaymentIntent::STATUS_CREATED,
        PaymentIntent::STATUS_AWAITING_PAYMENT,
        PaymentIntent::STATUS_EXPIRED,
        PaymentIntent::STATUS_LATE_PERIOD_REVIEW,
    ];

    public function __construct(
        private readonly SnapBiSignatureService $signature,
        private readonly SettlePaymentIntentAction $settle,
    ) {}

    public function __invoke(Request $request, SnapBiConnection $connection): JsonResponse
    {
        if (! $connection->is_active) {
            throw new NotFoundHttpException;
        }

        if (! $this->ipAllowed($request, $connection)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $externalId = $this->verifiedExternalId($request, $connection);

        if ($externalId === null) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload)) {
            return response()->json(['message' => 'Invalid payload.'], 400);
        }

        $virtualAccountNo = $this->limitedString($payload, ['virtualAccountNo', 'virtual_account_no', 'customerNo', 'vaNumber', 'va_number'], 64);
        $paymentRequestId = $this->limitedString($payload, ['paymentRequestId', 'payment_request_id', 'originalPartnerReferenceNo', 'partnerReferenceNo'], 128);
        $eventDate = $this->eventDateWib($payload);
        $context = [
            'merchant_reference' => $this->limitedString($payload, ['originalPartnerReferenceNo', 'partnerReferenceNo', 'merchantReference', 'merchant_reference', 'reference', 'referenceNo'], 64),
            'provider_reference' => $this->limitedString($payload, ['originalReferenceNo', 'providerIntentId', 'provider_intent_id', 'externalId', 'external_id'], 128),
            'virtual_account_no' => $virtualAccountNo,
        ];

        $lock = Cache::lock("snap_bi:wh:{$connection->id}:{$externalId}", 15);

        if (! $lock->get()) {
            return $this->acknowledged();
        }

        try {
            $existing = $this->findExistingEvent($connection, $externalId, $eventDate, $virtualAccountNo, $paymentRequestId);

            if ($existing !== null && $existing->status !== 'failed_retryable') {
                return $this->acknowledged();
            }

            $event = $existing ?? $this->insertEvent($connection, $externalId, $eventDate, $virtualAccountNo, $paymentRequestId, $payload);

            if ($event === null) {
                return $this->acknowledged();
            }

            if ($existing !== null) {
                $event->forceFill([
                    'status' => 'received',
                    'error_message' => null,
                    'payload' => $payload,
                    'response_code' => self::ACK_CODE,
                    'processed_at' => null,
                ])->save();
            }

            try {
                $this->processEvent($event, $connection, $payload, $context);
            } catch (Throwable $exception) {
                report($exception);
                $event->forceFill([
                    'status' => 'failed_retryable',
                    'error_message' => Str::limit($exception::class . ': ' . $exception->getMessage(), 500, ''),
                    'processed_at' => now(),
                ])->save();

                return response()->json(['message' => 'Webhook processing failed.'], 500);
            }

            return $this->acknowledged();
        } finally {
            $lock->release();
        }
    }

    private function verifiedExternalId(Request $request, SnapBiConnection $connection): ?string
    {
        $timestamp = trim((string) $request->header('X-TIMESTAMP', ''));
        $externalId = trim((string) $request->header('X-EXTERNAL-ID', ''));
        $signature = trim((string) $request->header('X-SIGNATURE', ''));

        if ($timestamp === '' || $signature === '' || preg_match(self::EXTERNAL_ID_PATTERN, $externalId) !== 1) {
            return null;
        }

        try {
            $valid = $this->signature->verifyInboundRequest(
                (string) $connection->inbound_signature_mode,
                $request->getMethod(),
                $request->getPathInfo(),
                $request->getContent(),
                $timestamp,
                $signature,
                null,
                $connection->bank_public_key_pem,
                $connection->webhook_secret_encrypted,
            );
        } catch (Throwable) {
            $valid = false;
        }

        return $valid ? $externalId : null;
    }

    private function findExistingEvent(
        SnapBiConnection $connection,
        string $externalId,
        string $eventDate,
        ?string $virtualAccountNo,
        ?string $paymentRequestId,
    ): ?SnapBiWebhookEvent {
        $event = SnapBiWebhookEvent::query()
            ->where('snap_bi_connection_id', $connection->id)
            ->where('external_id', $externalId)
            ->where('event_date_wib', $eventDate)
            ->first();

        if ($event !== null || $virtualAccountNo === null || $paymentRequestId === null) {
            return $event;
        }

        return SnapBiWebhookEvent::query()
            ->where('snap_bi_connection_id', $connection->id)
            ->where('virtual_account_no', $virtualAccountNo)
            ->where('payment_request_id', $paymentRequestId)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function insertEvent(
        SnapBiConnection $connection,
        string $externalId,
        string $eventDate,
        ?string $virtualAccountNo,
        ?string $paymentRequestId,
        array $payload,
    ): ?SnapBiWebhookEvent {
        try {
            return SnapBiWebhookEvent::query()->create([
                'company_id' => $connection->company_id,
                'snap_bi_connection_id' => $connection->id,
                'external_id' => $externalId,
                'event_date_wib' => $eventDate,
                'virtual_account_no' => $virtualAccountNo,
                'payment_request_id' => $paymentRequestId,
                'signature_mode' => (string) $connection->inbound_signature_mode,
                'status' => 'received',
                'payload' => $payload,
                'response_code' => self::ACK_CODE,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{merchant_reference: string|null, provider_reference: string|null, virtual_account_no: string|null}  $context
     */
    private function processEvent(
        SnapBiWebhookEvent $event,
        SnapBiConnection $connection,
        array $payload,
        array $context,
    ): void {
        $intent = $this->findOpenIntent($connection, $context);

        if ($intent === null) {
            $event->forceFill([
                'status' => 'processed_unmatched',
                'processed_at' => now(),
            ])->save();

            return;
        }

        $gross = $this->extractAmount($payload, ['amount', 'totalAmount', 'paidAmount', 'nominal']) ?? '0.00';
        $fee = $this->extractAmount($payload, ['fee', 'gatewayFee', 'mdr', 'adminFee']) ?? '0.00';

        if (bccomp($gross, '0.00', 2) <= 0) {
            $event->forceFill([
                'payment_intent_id' => $intent->id,
                'status' => 'failed_retryable',
                'error_message' => 'invalid_paid_amount',
                'processed_at' => now(),
            ])->save();

            return;
        }

        $settled = $this->settle->execute(
            $intent->id,
            GatewayStatusInquiryResult::STATUS_PAID,
            $gross,
            $fee,
            $this->parsePaidAt($payload),
        );

        $status = match (true) {
            $settled->status === PaymentIntent::STATUS_LATE_PERIOD_REVIEW => 'quarantined_period_closed',
            $this->isSettled($settled) => 'processed',
            default => 'failed_retryable',
        };

        $event->forceFill([
            'payment_intent_id' => $settled->id,
            'status' => $status,
            'error_message' => $status === 'failed_retryable' ? 'invalid_paid_amount' : null,
            'processed_at' => now(),
        ])->save();
    }

    /**
     * @param  array{merchant_reference: string|null, provider_reference: string|null, virtual_account_no: string|null}  $context
     */
    private function findOpenIntent(SnapBiConnection $connection, array $context): ?PaymentIntent
    {
        $base = fn () => PaymentIntent::query()
            ->where('company_id', $connection->company_id)
            ->whereIn('status', self::MATCHABLE_INTENT_STATUSES);

        if ($context['merchant_reference'] !== null) {
            $intent = $base()->where('merchant_reference', $context['merchant_reference'])->first();

            if ($intent !== null) {
                return $intent;
            }
        }

        if ($context['provider_reference'] !== null) {
            $intent = $base()->where('provider_intent_id', $context['provider_reference'])->first();

            if ($intent !== null) {
                return $intent;
            }
        }

        if ($context['virtual_account_no'] !== null) {
            foreach (['va_number', 'vaNumber', 'virtual_account_no'] as $key) {
                $intent = $base()->where("presentation_payload->{$key}", $context['virtual_account_no'])->first();

                if ($intent !== null) {
                    return $intent;
                }
            }
        }

        return null;
    }

    private function isSettled(PaymentIntent $intent): bool
    {
        return $intent->ar_receipt_id !== null
            || in_array($intent->status, [
                PaymentIntent::STATUS_SUCCEEDED,
                PaymentIntent::STATUS_PARTIALLY_PAID,
                PaymentIntent::STATUS_OVERPAID_SETTLED,
            ], true);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function eventDateWib(array $payload): string
    {
        foreach (['trxDateTime', 'transactionDate', 'transaction_date', 'eventDate', 'event_date'] as $key) {
            $value = $payload[$key] ?? null;

            if (! is_string($value) && ! is_int($value)) {
                continue;
            }

            try {
                return CarbonImmutable::parse((string) $value)
                    ->setTimezone('Asia/Jakarta')
                    ->toDateString();
            } catch (Throwable) {
                continue;
            }
        }

        return now('Asia/Jakarta')->toDateString();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function parsePaidAt(array $payload): ?CarbonImmutable
    {
        foreach (['trxDateTime', 'transactionDate', 'transaction_date', 'paidAt', 'paid_at'] as $key) {
            $value = $payload[$key] ?? null;

            if (! is_string($value) && ! is_int($value)) {
                continue;
            }

            try {
                return CarbonImmutable::parse((string) $value);
            } catch (Throwable) {
                continue;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $keys
     */
    private function extractAmount(array $payload, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $payload[$key] ?? null;

            if (is_array($value)) {
                $value = $value['value'] ?? $value['amount'] ?? null;
            }

            if (is_int($value) || is_float($value)) {
                $value = is_float($value) ? sprintf('%.2F', $value) : (string) $value;
            }

            if (! is_string($value)) {
                continue;
            }

            $normalized = str_replace(',', '', trim($value));

            if (preg_match('/\A\d{1,13}(?:\.\d{1,2})?\z/', $normalized) === 1) {
                return bcadd($normalized, '0', 2);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $keys
     */
    private function limitedString(array $payload, array $keys, int $maxLength): ?string
    {
        foreach ($keys as $key) {
            $value = $payload[$key] ?? null;

            if (is_int($value)) {
                $value = (string) $value;
            }

            if (is_string($value) && trim($value) !== '') {
                return Str::limit(trim($value), $maxLength, '');
            }
        }

        return null;
    }

    private function ipAllowed(Request $request, SnapBiConnection $connection): bool
    {
        $cidrs = $connection->allowed_webhook_cidrs;

        if ($cidrs === null || $cidrs === []) {
            return true;
        }

        $ip = $request->ip();

        if (! is_string($ip) || $ip === '') {
            return false;
        }

        $valid = [];

        foreach ($cidrs as $cidr) {
            if (! $this->isValidCidr($cidr)) {
                return false;
            }

            $valid[] = $cidr;
        }

        return IpUtils::checkIp($ip, $valid);
    }

    private function isValidCidr(mixed $cidr): bool
    {
        if (! is_string($cidr) || $cidr === '') {
            return false;
        }

        $parts = explode('/', $cidr);

        if (count($parts) > 2) {
            return false;
        }

        $address = $parts[0];
        $isIpv4 = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $isIpv6 = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;

        if (! $isIpv4 && ! $isIpv6) {
            return false;
        }

        if (count($parts) === 1) {
            return true;
        }

        if (preg_match('/\A\d{1,3}\z/', $parts[1]) !== 1) {
            return false;
        }

        $bits = (int) $parts[1];

        return $bits >= 1 && $bits <= ($isIpv4 ? 32 : 128);
    }

    private function acknowledged(): JsonResponse
    {
        return response()->json([
            'responseCode' => self::ACK_CODE,
            'responseMessage' => 'Successful',
        ]);
    }
}
