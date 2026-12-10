<?php

declare(strict_types=1);

namespace App\Services\PaymentGateway\Drivers;

use App\Contracts\PaymentGateway\PaymentGatewayDriver;
use App\DTOs\PaymentGateway\CreatePaymentIntentInput;
use App\DTOs\PaymentGateway\GatewayIntentResult;
use App\DTOs\PaymentGateway\GatewayStatusInquiryResult;
use App\DTOs\PaymentGateway\VerifiedWebhookPayload;
use App\Exceptions\PaymentGateway\WebhookSignatureException;
use App\Models\Company;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\Setting;
use App\Support\Accounting\BcMath;
use Carbon\CarbonInterface;
use Closure;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Adapter opsional Xendit (Payment Requests API) di balik kontrak PaymentGatewayDriver.
 * Kredensial dibaca per perusahaan dari `credentials_encrypted`; tidak ada kredensial global.
 */
class XenditPaymentGatewayDriver implements PaymentGatewayDriver
{
    private const DEFAULT_BASE_URL = 'https://api.xendit.co';

    private const DEFAULT_API_VERSION = '2022-07-31';

    private const WEBHOOK_TOLERANCE_SECONDS = 300;

    private const DISPLAY_NAME_MAX_LENGTH = 50;

    /** Batas kolom provider_event_id (VARCHAR(191)). */
    private const EVENT_ID_MAX_LENGTH = 191;

    private const MAX_INTEGER_DIGITS = 16;

    private const REDACTED = '[REDACTED]';

    public function driverKey(): string
    {
        return 'xendit';
    }

    public function createIntent(PaymentGatewayConfig $config, CreatePaymentIntentInput $input): GatewayIntentResult
    {
        $currency = strtoupper($input->currency);
        $payload = [
            'reference_id' => $input->merchantReference,
            'currency' => $currency,
            'amount' => $this->requestAmount($input->amount, $currency),
            'description' => $input->description,
            'payment_method' => $this->paymentMethodPayload($config, $input),
        ];

        $response = $this->send($config, fn (PendingRequest $client): Response => $client
            ->withHeaders(['idempotency-key' => $input->merchantReference])
            ->post('/payment_requests', $payload));

        /** @var array<string, mixed> $body */
        $body = (array) $response->json();

        $providerIntentId = $body['id'] ?? null;
        if (! is_string($providerIntentId) || $providerIntentId === '') {
            throw new InvalidArgumentException('Xendit response does not contain a payment request id.');
        }

        return new GatewayIntentResult(
            providerIntentId: $providerIntentId,
            presentation: $this->extractPresentation($body),
            expiresAt: $input->expiresAt,
        );
    }

    public function cancelIntent(PaymentGatewayConfig $config, PaymentIntent $intent): void
    {
        $providerIntentId = (string) $intent->provider_intent_id;
        if ($providerIntentId === '') {
            return;
        }

        $this->send($config, fn (PendingRequest $client): Response => $client
            ->post('/payment_requests/' . rawurlencode($providerIntentId) . '/cancel'));
    }

    public function inquireStatus(PaymentGatewayConfig $config, PaymentIntent $intent): GatewayStatusInquiryResult
    {
        $providerIntentId = (string) $intent->provider_intent_id;
        if ($providerIntentId === '') {
            throw new InvalidArgumentException('Payment intent has no provider intent id to inquire.');
        }

        $response = $this->send($config, fn (PendingRequest $client): Response => $client
            ->get('/payment_requests/' . rawurlencode($providerIntentId)));

        /** @var array<string, mixed> $body */
        $body = (array) $response->json();
        // Respons GET /payment_requests/{id} tidak memiliki field `event`.
        $status = $this->mapStatus($this->stringValue($body['status'] ?? null), '');
        $isPaid = $status === GatewayStatusInquiryResult::STATUS_PAID;

        return new GatewayStatusInquiryResult(
            status: $status,
            paidGrossAmount: $isPaid
                ? $this->paidAmount($body)
                : '0.00',
            gatewayFeeAmount: $isPaid ? $this->decimal($body['fee_amount'] ?? $body['fee'] ?? null) : '0.00',
            providerTransactionId: $this->nullableString($body['latest_payment_id'] ?? $body['payment_id'] ?? null),
            paidAt: $isPaid ? $this->parseDate($body['updated'] ?? $body['created'] ?? null) : null,
        );
    }

    public function verifyAndParseWebhook(PaymentGatewayConfig $config, Request $request): VerifiedWebhookPayload
    {
        $expectedSecret = (string) $config->webhook_secret_encrypted;
        $token = $request->headers->get('x-callback-token');

        if ($expectedSecret === '' || ! is_string($token) || $token === '' || ! hash_equals($expectedSecret, $token)) {
            throw WebhookSignatureException::invalid('Xendit callback token mismatch.');
        }

        $this->assertFreshTimestamp($request);

        /** @var array<string, mixed> $payload */
        $payload = $request->json()->all();
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;

        $merchantReference = $this->nullableString($data['reference_id'] ?? $payload['reference_id'] ?? null);
        $providerIntentId = $this->nullableString($data['payment_request_id'] ?? $data['id'] ?? null);
        $event = $this->stringValue($payload['event'] ?? null);
        $status = $this->mapStatus($this->stringValue($data['status'] ?? null), $event);
        $isPaid = $status === GatewayStatusInquiryResult::STATUS_PAID;

        $paidGross = $isPaid ? $this->paidAmount($data) : '0.00';
        $fee = $isPaid ? $this->decimal($data['fee_amount'] ?? $data['fee'] ?? null) : '0.00';
        $providerTransactionId = $this->nullableString($data['payment_id'] ?? $data['latest_payment_id'] ?? null);

        return new VerifiedWebhookPayload(
            providerEventId: $this->resolveEventId(
                $request,
                $payload,
                $event,
                $providerIntentId ?? $merchantReference,
                $providerTransactionId,
                $status,
                $paidGross,
            ),
            merchantReference: $merchantReference,
            providerIntentId: $providerIntentId,
            status: $status,
            paidGrossAmount: $paidGross,
            gatewayFeeAmount: $fee,
            providerTransactionId: $providerTransactionId,
            paidAt: $isPaid ? $this->parseDate($data['updated'] ?? $data['created'] ?? $payload['created'] ?? null) : null,
            rawPayload: $payload,
        );
    }

    /**
     * Menjalankan request dan memastikan secret_key tidak pernah bocor lewat pesan exception.
     *
     * @param  Closure(PendingRequest): Response  $call
     */
    private function send(PaymentGatewayConfig $config, Closure $call): Response
    {
        $secretKey = $this->secretKey($config);
        $client = $this->client($config, $secretKey);

        try {
            return $call($client)->throw();
        } catch (RequestException $e) {
            $body = $this->redact($e->response->body(), $secretKey);
            $headers = ['Content-Type' => $e->response->header('Content-Type') ?: 'application/json'];

            // Tanpa `previous` agar jejak exception asli (dengan secret) tidak ikut ke log.
            throw new RequestException(
                new Response(new PsrResponse($e->response->status(), $headers, $body)),
                $e->truncateExceptionsAt,
            );
        } catch (ConnectionException $e) {
            throw new ConnectionException($this->redact($e->getMessage(), $secretKey), (int) $e->getCode());
        }
    }

    private function redact(string $text, string $secretKey): string
    {
        $needles = [
            base64_encode($secretKey . ':'),
            rtrim(base64_encode($secretKey . ':'), '='),
            base64_encode($secretKey),
            rtrim(base64_encode($secretKey), '='),
            $secretKey,
        ];

        return str_replace(array_values(array_unique($needles)), self::REDACTED, $text);
    }

    private function secretKey(PaymentGatewayConfig $config): string
    {
        $credentials = $config->credentials_encrypted;

        $secretKey = $credentials['secret_key'] ?? null;
        if (! is_string($secretKey) || trim($secretKey) === '') {
            throw new InvalidArgumentException('Xendit secret_key is not configured for this company.');
        }

        return $secretKey;
    }

    private function client(PaymentGatewayConfig $config, string $secretKey): PendingRequest
    {
        $credentials = $config->credentials_encrypted;
        $apiVersion = $credentials['api_version'] ?? null;

        return Http::baseUrl($this->baseUrl($credentials['base_url'] ?? null))
            ->withBasicAuth($secretKey, '')
            ->withHeaders(['api-version' => is_string($apiVersion) && $apiVersion !== '' ? $apiVersion : self::DEFAULT_API_VERSION])
            ->timeout(15)
            ->acceptJson();
    }

    /**
     * Basic Auth hanya boleh dikirim lewat HTTPS dan base_url tidak boleh memuat userinfo.
     */
    private function baseUrl(mixed $baseUrl): string
    {
        if (! is_string($baseUrl) || trim($baseUrl) === '') {
            return self::DEFAULT_BASE_URL;
        }

        $baseUrl = trim($baseUrl);
        $parts = parse_url($baseUrl);

        if (
            $parts === false
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || ($parts['host'] ?? '') === ''
            || ($parts['user'] ?? '') !== ''
            || ($parts['pass'] ?? '') !== ''
            || str_contains($baseUrl, '@')
        ) {
            throw new InvalidArgumentException('Xendit base_url must be an https URL without embedded credentials.');
        }

        return rtrim($baseUrl, '/');
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentMethodPayload(PaymentGatewayConfig $config, CreatePaymentIntentInput $input): array
    {
        $expiresAt = $input->expiresAt->toIso8601ZuluString();
        $channelCode = strtoupper($input->channelCode);

        return match ($input->channelCategory) {
            'virtual_account' => [
                'type' => 'VIRTUAL_ACCOUNT',
                'reusability' => 'ONE_TIME_USE',
                'virtual_account' => [
                    'channel_code' => $channelCode,
                    'channel_properties' => [
                        'customer_name' => $this->displayName($config),
                        'expires_at' => $expiresAt,
                    ],
                ],
            ],
            'qris' => [
                'type' => 'QR_CODE',
                'reusability' => 'ONE_TIME_USE',
                'qr_code' => [
                    'channel_code' => $channelCode !== '' ? $channelCode : 'QRIS',
                    'channel_properties' => ['expires_at' => $expiresAt],
                ],
            ],
            'ewallet' => [
                'type' => 'EWALLET',
                'reusability' => 'ONE_TIME_USE',
                'ewallet' => [
                    'channel_code' => $channelCode,
                    'channel_properties' => array_filter([
                        'success_return_url' => $this->returnUrl($config),
                    ]),
                ],
            ],
            default => throw new InvalidArgumentException("Unsupported Xendit channel category [{$input->channelCategory}]."),
        };
    }

    private function returnUrl(PaymentGatewayConfig $config): ?string
    {
        $credentials = $config->credentials_encrypted;
        $url = $credentials['success_return_url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    private function displayName(PaymentGatewayConfig $config): string
    {
        $company = $config->company;
        $name = ($company instanceof Company ? $company->name : '') ?: (string) Setting::get('company_name', (string) config('app.name', 'Company'));
        $name = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^A-Za-z0-9 ]/', '', $name)));
        $name = trim(substr($name, 0, self::DISPLAY_NAME_MAX_LENGTH));

        return $name !== '' ? $name : 'Company';
    }

    private function requestAmount(string $amount, string $currency): int|string
    {
        if (! preg_match('/^(\d+)(\.\d+)?$/', $amount, $matches)) {
            throw new InvalidArgumentException('Payment amount must be a plain decimal string.');
        }

        if (strlen(ltrim($matches[1], '0')) > self::MAX_INTEGER_DIGITS) {
            throw new InvalidArgumentException('Payment amount exceeds the supported number of integer digits.');
        }

        if (bccomp($amount, '0.00', 2) <= 0) {
            throw new InvalidArgumentException('Payment amount must be greater than zero.');
        }

        if ($currency === 'IDR') {
            if (bccomp($amount, bcadd($amount, '0', 0), 2) !== 0) {
                throw new InvalidArgumentException('IDR payment amount must be a whole number without fractional cents.');
            }

            return (int) bcadd($amount, '0', 0);
        }

        return bcadd($amount, '0.00', 2);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function extractPresentation(array $body): array
    {
        $presentation = [];
        $method = is_array($body['payment_method'] ?? null) ? $body['payment_method'] : [];

        $vaNumber = data_get($method, 'virtual_account.channel_properties.virtual_account_number');
        if (is_string($vaNumber) && $vaNumber !== '') {
            $presentation['va_number'] = $vaNumber;
        }

        $qrString = data_get($method, 'qr_code.channel_properties.qr_string');
        if (is_string($qrString) && $qrString !== '') {
            $presentation['qr_string'] = $qrString;
        }

        $actions = is_array($body['actions'] ?? null) ? $body['actions'] : [];
        foreach ($actions as $action) {
            $url = is_array($action) ? ($action['url'] ?? null) : null;
            if (is_string($url) && $url !== '') {
                $presentation['redirect_url'] = $url;
                break;
            }
        }

        return $presentation;
    }

    /**
     * Hanya SUCCEEDED pada event pembayaran masuk (`payment.*` / `payment_request.*`) yang berarti lunas.
     * Callback token berlaku untuk seluruh akun bisnis, jadi event lain (refund, payout, disbursement, ...)
     * tidak pernah boleh dipetakan menjadi lunas. ACCEPTING_PAYMENTS / PENDING / REQUIRES_ACTION tetap pending.
     */
    private function mapStatus(string $status, string $event = ''): string
    {
        if ($event !== '' && ! $this->isIncomingPaymentEvent($event)) {
            return GatewayStatusInquiryResult::STATUS_PENDING;
        }

        $status = strtoupper($status);
        if ($status === '') {
            $status = strtoupper($event);
        }

        return match (true) {
            $status === 'SUCCEEDED' || str_ends_with($status, '.SUCCEEDED') => GatewayStatusInquiryResult::STATUS_PAID,
            $status === 'EXPIRED' || str_ends_with($status, '.EXPIRED') => GatewayStatusInquiryResult::STATUS_EXPIRED,
            in_array($status, ['CANCELED', 'CANCELLED'], true) || str_ends_with($status, '.CANCELED') || str_ends_with($status, '.CANCELLED') => GatewayStatusInquiryResult::STATUS_CANCELLED,
            $status === 'FAILED' || str_ends_with($status, '.FAILED') || str_ends_with($status, '.FAILURE') => GatewayStatusInquiryResult::STATUS_FAILED,
            default => GatewayStatusInquiryResult::STATUS_PENDING,
        };
    }

    private function isIncomingPaymentEvent(string $event): bool
    {
        $event = strtolower($event);

        return str_starts_with($event, 'payment.') || str_starts_with($event, 'payment_request.');
    }

    private function assertFreshTimestamp(Request $request): void
    {
        if (! $request->headers->has('webhook-timestamp')) {
            return;
        }

        $timestamp = $request->headers->get('webhook-timestamp');

        if (! is_string($timestamp) || ! ctype_digit($timestamp) || abs(now()->timestamp - (int) $timestamp) > self::WEBHOOK_TOLERANCE_SECONDS) {
            throw WebhookSignatureException::invalid('Xendit webhook timestamp is missing or outside the tolerance window.');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveEventId(
        Request $request,
        array $payload,
        string $event,
        ?string $providerIntentId,
        ?string $providerTransactionId,
        string $status,
        string $paidGross,
    ): string {
        $headerId = $request->headers->get('webhook-id');
        if (is_string($headerId) && $headerId !== '') {
            return $this->fitEventId($headerId);
        }

        $id = $this->nullableString($payload['id'] ?? null);
        if ($id !== null && $event !== '') {
            return $this->fitEventId($id . ':' . $event);
        }

        return hash('sha256', 'xendit:' . ($providerIntentId ?? '') . ':' . ($providerTransactionId ?? '') . ":{$status}:{$paidGross}");
    }

    private function fitEventId(string $eventId): string
    {
        return strlen($eventId) > self::EVENT_ID_MAX_LENGTH ? 'xendit:wh:' . hash('sha256', $eventId) : $eventId;
    }

    /**
     * Nominal dibayar: captured_amount / request_amount / amount; bila kosong atau nol, jumlahkan captures[*].capture_amount.
     *
     * @param  array<string, mixed>  $data
     */
    private function paidAmount(array $data): string
    {
        foreach (['captured_amount', 'request_amount', 'amount'] as $key) {
            $amount = $this->decimal($data[$key] ?? null);
            if (bccomp($amount, '0.00', 2) > 0) {
                return $amount;
            }
        }

        $total = '0.00';
        $captures = is_array($data['captures'] ?? null) ? $data['captures'] : [];
        foreach ($captures as $capture) {
            if (is_array($capture)) {
                $total = bcadd($total, $this->decimal($capture['capture_amount'] ?? null), 2);
            }
        }

        return $total;
    }

    /**
     * Menormalkan nominal JSON (int/float/string) ke string desimal 2 digit tanpa notasi ilmiah.
     */
    private function decimal(mixed $raw): string
    {
        $value = match (true) {
            is_int($raw) => (string) $raw,
            is_float($raw) => number_format($raw, 6, '.', ''),
            is_string($raw) => $raw,
            default => '0',
        };

        if (! preg_match('/^\d+(\.\d+)?$/', $value)) {
            return '0.00';
        }

        return BcMath::round($value, 2);
    }

    private function parseDate(mixed $raw): ?CarbonInterface
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw);
        } catch (Throwable) {
            return null;
        }
    }

    private function stringValue(mixed $raw): string
    {
        return is_string($raw) ? $raw : '';
    }

    private function nullableString(mixed $raw): ?string
    {
        return is_string($raw) && $raw !== '' ? $raw : null;
    }
}
