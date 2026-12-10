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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Adapter opsional Duitku (Merchant API v2) di balik kontrak PaymentGatewayDriver.
 * Kredensial dibaca per perusahaan dari `credentials_encrypted`; tidak ada kredensial global.
 *
 * Tanda tangan per endpoint (semua MD5 sesuai spesifikasi Duitku v2):
 * - inquiry:           md5(merchantCode . merchantOrderId . paymentAmount . apiKey)
 * - transactionStatus: md5(merchantCode . merchantOrderId . apiKey)
 * - callback:          md5(merchantCode . amount . merchantOrderId . apiKey)
 *
 * Hanya field JSON terstruktur yang dibaca; tidak ada pengambilan/scraping HTML pihak ketiga.
 */
class DuitkuPaymentGatewayDriver implements PaymentGatewayDriver
{
    private const DEFAULT_SANDBOX_BASE_URL = 'https://sandbox.duitku.com/webapi';

    private const DEFAULT_PRODUCTION_BASE_URL = 'https://passport.duitku.com/webapi';

    private const INQUIRY_PATH = '/api/merchant/v2/inquiry';

    private const STATUS_PATH = '/api/merchant/transactionStatus';

    private const DISPLAY_NAME_MAX_LENGTH = 20;

    private const FALLBACK_CUSTOMER_EMAIL = 'noreply@example.com';

    private const REDACTED = '[REDACTED]';

    private const MAX_INTEGER_DIGITS = 16;

    public function driverKey(): string
    {
        return 'duitku';
    }

    public function createIntent(PaymentGatewayConfig $config, CreatePaymentIntentInput $input): GatewayIntentResult
    {
        if (strtoupper($input->currency) !== 'IDR') {
            throw new InvalidArgumentException('Duitku only supports IDR payments.');
        }

        [$merchantCode, $apiKey] = $this->credentials($config);
        $amount = $this->integerAmount($input->amount);
        $paymentMethod = DuitkuChannelCatalog::resolvePaymentMethod($input->channelCategory, $input->channelCode);

        $payload = array_filter([
            'merchantCode' => $merchantCode,
            'paymentAmount' => (int) $amount,
            'paymentMethod' => $paymentMethod,
            'merchantOrderId' => $input->merchantReference,
            'productDetails' => $input->description,
            'customerVaName' => $this->displayName($config),
            'email' => $input->customerEmail ?: self::FALLBACK_CUSTOMER_EMAIL,
            'phoneNumber' => $input->customerPhone,
            'callbackUrl' => $this->optionalCredential($config, 'callback_url'),
            'returnUrl' => $this->optionalCredential($config, 'return_url'),
            'expiryPeriod' => $this->expiryMinutes($input),
            'signature' => md5($merchantCode . $input->merchantReference . $amount . $apiKey),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $client = $this->client($config);

        try {
            $response = $client->post(self::INQUIRY_PATH, $payload)->throw();

            /** @var array<string, mixed> $body */
            $body = (array) $response->json();

            if (($body['statusCode'] ?? null) !== '00') {
                throw new InvalidArgumentException('Duitku inquiry was rejected: ' . $this->stringValue($body['statusMessage'] ?? null));
            }

            $reference = $this->nullableString($body['reference'] ?? null);
            if ($reference === null) {
                throw new InvalidArgumentException('Duitku response does not contain a reference.');
            }

            return new GatewayIntentResult(
                providerIntentId: $reference,
                presentation: $this->extractPresentation($body),
                expiresAt: $input->expiresAt,
            );
        } catch (RequestException|ConnectionException|InvalidArgumentException $e) {
            throw $this->sanitizedException($e, $config);
        }
    }

    public function cancelIntent(PaymentGatewayConfig $config, PaymentIntent $intent): void
    {
        // Intentionally empty. Duitku Merchant API v2 has no one-shot cancel endpoint;
        // the local intent is cancelled by CancelActivePaymentIntentsAction and the
        // provider-side instruction simply expires.
    }

    public function inquireStatus(PaymentGatewayConfig $config, PaymentIntent $intent): GatewayStatusInquiryResult
    {
        $merchantOrderId = (string) $intent->merchant_reference;
        if ($merchantOrderId === '') {
            throw new InvalidArgumentException('Payment intent has no merchant reference to inquire.');
        }

        [$merchantCode, $apiKey] = $this->credentials($config);

        $client = $this->client($config);

        try {
            $response = $client->post(self::STATUS_PATH, [
                'merchantCode' => $merchantCode,
                'merchantOrderId' => $merchantOrderId,
                'signature' => md5($merchantCode . $merchantOrderId . $apiKey),
            ])->throw();

            /** @var array<string, mixed> $body */
            $body = (array) $response->json();
            $status = match ($this->stringValue($body['statusCode'] ?? null)) {
                '00' => GatewayStatusInquiryResult::STATUS_PAID,
                '02' => GatewayStatusInquiryResult::STATUS_EXPIRED,
                default => GatewayStatusInquiryResult::STATUS_PENDING,
            };
            $isPaid = $status === GatewayStatusInquiryResult::STATUS_PAID;

            return new GatewayStatusInquiryResult(
                status: $status,
                paidGrossAmount: $isPaid ? $this->decimal($body['amount'] ?? null) : '0.00',
                gatewayFeeAmount: $isPaid ? $this->decimal($body['fee'] ?? null) : '0.00',
                providerTransactionId: $this->nullableString($body['reference'] ?? null),
                paidAt: $isPaid ? Carbon::now() : null,
            );
        } catch (RequestException|ConnectionException|InvalidArgumentException $e) {
            throw $this->sanitizedException($e, $config);
        }
    }

    public function verifyAndParseWebhook(PaymentGatewayConfig $config, Request $request): VerifiedWebhookPayload
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->isJson() ? $request->json()->all() : $request->all();

        $merchantCode = $payload['merchantCode'] ?? null;
        $amount = $payload['amount'] ?? null;
        $merchantOrderId = $payload['merchantOrderId'] ?? null;
        $signature = $payload['signature'] ?? null;

        foreach ([$merchantCode, $amount, $merchantOrderId, $signature] as $field) {
            if (! is_string($field) || $field === '') {
                throw WebhookSignatureException::invalid('Duitku callback is missing required scalar fields.');
            }
        }

        /** @var string $merchantCode */
        /** @var string $amount */
        /** @var string $merchantOrderId */
        /** @var string $signature */
        $ownMerchantCode = $config->credentials_encrypted['merchant_code'] ?? null;
        if (! is_string($ownMerchantCode) || $ownMerchantCode === '' || ! hash_equals($ownMerchantCode, $merchantCode)) {
            throw WebhookSignatureException::invalid('Duitku callback merchant code mismatch.');
        }

        if (! preg_match('/^\d+(\.\d+)?$/', $amount)) {
            throw WebhookSignatureException::invalid('Duitku callback amount is not a plain decimal.');
        }

        $callbackKey = (string) $config->webhook_secret_encrypted;
        if (trim($callbackKey) === '') {
            $callbackKey = $this->stringValue($config->credentials_encrypted['api_key'] ?? null);
        }
        if (trim($callbackKey) === '') {
            throw WebhookSignatureException::invalid('Duitku callback key is not configured.');
        }

        $expected = md5($merchantCode . $amount . $merchantOrderId . $callbackKey);
        if (! hash_equals(strtolower($expected), strtolower($signature))) {
            throw WebhookSignatureException::invalid('Duitku callback signature mismatch.');
        }

        $resultCode = $this->stringValue($payload['resultCode'] ?? null);
        $status = match ($resultCode) {
            '00' => GatewayStatusInquiryResult::STATUS_PAID,
            '01' => GatewayStatusInquiryResult::STATUS_FAILED,
            '02' => GatewayStatusInquiryResult::STATUS_EXPIRED,
            default => GatewayStatusInquiryResult::STATUS_PENDING,
        };
        $isPaid = $status === GatewayStatusInquiryResult::STATUS_PAID;

        $providerIntentId = $this->nullableString($payload['reference'] ?? null);
        $providerTransactionId = $this->nullableString($payload['publisherOrderId'] ?? null);
        $normalizedAmount = $this->decimal($amount);

        return new VerifiedWebhookPayload(
            providerEventId: hash('sha256', "duitku:{$merchantOrderId}:{$providerIntentId}:" . ($providerTransactionId ?? '') . ":{$resultCode}:{$normalizedAmount}"),
            merchantReference: $merchantOrderId,
            providerIntentId: $providerIntentId,
            status: $status,
            paidGrossAmount: $isPaid ? $normalizedAmount : '0.00',
            gatewayFeeAmount: $isPaid ? $this->decimal($payload['fee'] ?? null) : '0.00',
            providerTransactionId: $providerTransactionId ?? $providerIntentId,
            paidAt: $isPaid ? Carbon::now() : null,
            rawPayload: $payload,
        );
    }

    private function client(PaymentGatewayConfig $config): PendingRequest
    {
        $credentials = $config->credentials_encrypted;

        $key = $config->is_sandbox ? 'sandbox_base_url' : 'production_base_url';
        $default = $config->is_sandbox ? self::DEFAULT_SANDBOX_BASE_URL : self::DEFAULT_PRODUCTION_BASE_URL;
        $configured = $credentials[$key] ?? null;
        if (! is_string($configured) || trim($configured) === '') {
            $configured = $credentials['base_url'] ?? null;
        }

        $baseUrl = $this->assertSafeBaseUrl(is_string($configured) && trim($configured) !== '' ? trim($configured) : $default);

        return Http::baseUrl($baseUrl)
            ->timeout(15)
            ->acceptJson()
            ->asJson();
    }

    /**
     * Base URL wajib https, host non-kosong, tanpa userinfo/query/fragment (anti SSRF & kebocoran kredensial).
     * Pesan error sengaja tidak memuat URL agar userinfo tidak ikut bocor.
     */
    private function assertSafeBaseUrl(string $url): string
    {
        $parts = preg_match('/[\s\\\\\x00-\x1F\x7F]/', $url) === 1 ? false : parse_url($url);

        if (
            ! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || trim((string) ($parts['host'] ?? '')) === ''
            || array_key_exists('user', $parts)
            || array_key_exists('pass', $parts)
            || array_key_exists('query', $parts)
            || array_key_exists('fragment', $parts)
            || str_contains($url, '@')
            || str_contains($url, '?')
            || str_contains($url, '#')
        ) {
            throw new InvalidArgumentException('Duitku base url must be an https url without credentials, query, or fragment.');
        }

        return rtrim($url, '/');
    }

    /**
     * Membangun exception baru yang bebas api_key/webhook_secret. Exception sumber hanya
     * dilampirkan sebagai $previous bila pesannya bersih dan bukan RequestException
     * (yang membawa body respons mentah).
     */
    private function sanitizedException(Throwable $e, PaymentGatewayConfig $config): Throwable
    {
        $secrets = array_filter([
            $this->stringValue($config->credentials_encrypted['api_key'] ?? null),
            (string) $config->webhook_secret_encrypted,
        ], static fn (string $secret): bool => $secret !== '');
        usort($secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $original = $e->getMessage();
        $message = $secrets === [] ? $original : str_replace($secrets, self::REDACTED, $original);
        $clean = $message === $original;

        if ($e instanceof InvalidArgumentException) {
            return new InvalidArgumentException($message, 0, $clean ? $e : null);
        }

        $prefix = $e instanceof ConnectionException ? 'Duitku connection failed: ' : 'Duitku request failed: ';

        return new RuntimeException($prefix . $message, 0, $clean && ! $e instanceof RequestException ? $e : null);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function credentials(PaymentGatewayConfig $config): array
    {
        $merchantCode = $config->credentials_encrypted['merchant_code'] ?? null;
        $apiKey = $config->credentials_encrypted['api_key'] ?? null;

        if (! is_string($merchantCode) || trim($merchantCode) === '' || ! is_string($apiKey) || trim($apiKey) === '') {
            throw new InvalidArgumentException('Duitku merchant_code and api_key are not configured for this company.');
        }

        return [$merchantCode, $apiKey];
    }

    private function optionalCredential(PaymentGatewayConfig $config, string $key): ?string
    {
        $value = $config->credentials_encrypted[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function displayName(PaymentGatewayConfig $config): string
    {
        $company = $config->company;
        $name = ($company instanceof Company ? $company->name : '') ?: (string) Setting::get('company_name', (string) config('app.name', 'Company'));
        $name = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^A-Za-z0-9 ]/', '', $name)));
        $name = trim(substr($name, 0, self::DISPLAY_NAME_MAX_LENGTH));

        return $name !== '' ? $name : 'Company';
    }

    private function integerAmount(string $amount): string
    {
        if (! preg_match('/^\d+(\.\d+)?$/', $amount)) {
            throw new InvalidArgumentException('Payment amount must be a plain decimal string.');
        }

        if (bccomp($amount, '0.00', 2) <= 0) {
            throw new InvalidArgumentException('Payment amount must be greater than zero.');
        }

        $integer = bcadd($amount, '0', 0);
        if (strlen(ltrim($integer, '0')) > self::MAX_INTEGER_DIGITS) {
            throw new InvalidArgumentException('Payment amount exceeds the supported size.');
        }

        // IDR di Duitku bilangan bulat: sen pecahan akan terpotong dan berselisih dengan requested_amount.
        $fraction = str_contains($amount, '.') ? substr($amount, strpos($amount, '.') + 1) : '';
        if (bccomp($amount, $integer, max(6, strlen($fraction))) !== 0) {
            throw new InvalidArgumentException('Duitku IDR payment amount must not contain fractional cents.');
        }

        return (string) (int) $integer;
    }

    private function expiryMinutes(CreatePaymentIntentInput $input): int
    {
        $minutes = (int) ceil(Carbon::now()->diffInSeconds($input->expiresAt, false) / 60);

        return max(1, $minutes);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function extractPresentation(array $body): array
    {
        $presentation = [];

        $map = [
            'vaNumber' => 'va_number',
            'qrString' => 'qr_string',
            'paymentUrl' => 'redirect_url',
            'paymentCode' => 'payment_code',
        ];

        foreach ($map as $source => $target) {
            $value = $this->nullableString($body[$source] ?? null);
            if ($value !== null) {
                $presentation[$target] = $value;
            }
        }

        return $presentation;
    }

    /**
     * Menormalkan nominal JSON/form (int/float/string) ke string desimal 2 digit tanpa notasi ilmiah.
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

    private function stringValue(mixed $raw): string
    {
        return is_string($raw) ? $raw : '';
    }

    private function nullableString(mixed $raw): ?string
    {
        return is_string($raw) && $raw !== '' ? $raw : null;
    }
}
