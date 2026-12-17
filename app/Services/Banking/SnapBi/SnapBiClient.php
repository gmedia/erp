<?php

namespace App\Services\Banking\SnapBi;

use App\Exceptions\ApiErrorException;
use App\Models\SnapBiConnection;
use App\Services\Webhooks\ValidatedWebhookTarget;
use App\Services\Webhooks\WebhookUrlValidator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Klien HTTPS SNAP BI per koneksi (T7B2-PR2, #1621).
 *
 * - Token B2B di-cache terenkripsi di Laravel Cache (Valkey di produksi) per perusahaan+koneksi.
 * - Setiap panggilan keluar memvalidasi URL lewat {@see WebhookUrlValidator} lalu mem-pin IP
 *   via `CURLOPT_RESOLVE`; redirect dinonaktifkan dan hanya HTTPS yang diizinkan (anti-SSRF).
 * - Tidak ada state statis (aman untuk Octane multi-node).
 */
class SnapBiClient
{
    private const TIMEOUT_SECONDS = 15;

    private const DEFAULT_TOKEN_TTL = 900;

    public function __construct(
        private readonly SnapBiSignatureService $signature,
        private readonly WebhookUrlValidator $urlValidator,
    ) {}

    public function fetchAccessToken(SnapBiConnection $connection): string
    {
        $this->assertActive($connection);

        $cacheKey = $this->tokenCacheKey($connection);
        $cached = Cache::get($cacheKey);

        if (is_string($cached) && $cached !== '') {
            try {
                return Crypt::decryptString($cached);
            } catch (DecryptException) {
                Cache::forget($cacheKey);
            }
        }

        $token = $this->requestAccessToken($connection);
        $ttl = max(30, $token['expires_in'] - 60);

        Cache::put(
            $cacheKey,
            Crypt::encryptString($token['access_token']),
            now()->addSeconds($ttl),
        );

        return $token['access_token'];
    }

    /**
     * @return array<string, mixed>
     */
    public function inquireBalance(SnapBiConnection $connection): array
    {
        return $this->serviceRequest($connection, (string) $connection->balance_inquiry_path, [
            'partnerReferenceNo' => $this->signature->generateExternalId(),
            'accountNo' => (string) $connection->account_no,
        ]);
    }

    /**
     * @return list<array{
     *     transaction_date: string,
     *     value_date: string|null,
     *     reference_number: string|null,
     *     description: string,
     *     debit_amount: string,
     *     credit_amount: string,
     *     running_balance: string|null
     * }>
     */
    public function pullStatementEntries(
        SnapBiConnection $connection,
        string $fromDate,
        string $toDate,
    ): array {
        $payload = $this->serviceRequest($connection, (string) $connection->bank_statement_path, [
            'partnerReferenceNo' => $this->signature->generateExternalId(),
            'accountNo' => (string) $connection->account_no,
            'fromDate' => $fromDate,
            'toDate' => $toDate,
        ]);

        return array_map(
            fn (mixed $entry): array => $this->normalizeEntry($entry),
            $this->extractEntries($payload),
        );
    }

    /**
     * @return array{access_token: string, expires_in: int}
     */
    private function requestAccessToken(SnapBiConnection $connection): array
    {
        $timestamp = $this->signature->formatTimestamp();
        $signature = $this->signature->signB2bToken(
            (string) $connection->client_id,
            $timestamp,
            (string) $connection->private_key_pem_encrypted,
        );
        $rawBody = $this->signature->serializeOutboundBody(['grantType' => 'client_credentials']);
        $target = $this->urlValidator->validate(
            $this->resolveUrl($connection, (string) $connection->token_path),
        );
        $response = $this->send($target, $rawBody, [
            'X-CLIENT-KEY' => (string) $connection->client_id,
            'X-TIMESTAMP' => $timestamp,
            'X-SIGNATURE' => $signature,
        ]);
        $payload = $this->decodeResponse($response);
        $token = $payload['accessToken'] ?? $payload['access_token'] ?? null;

        if (! is_string($token) || trim($token) === '') {
            throw ApiErrorException::translated(502, 'snap_bi.invalid_response', 'snap_bi.invalid_response');
        }

        $expiresIn = $payload['expiresIn'] ?? $payload['expires_in'] ?? self::DEFAULT_TOKEN_TTL;
        $expiresIn = is_numeric($expiresIn) ? (int) $expiresIn : self::DEFAULT_TOKEN_TTL;

        return [
            'access_token' => $token,
            'expires_in' => $expiresIn > 0 ? $expiresIn : self::DEFAULT_TOKEN_TTL,
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function serviceRequest(SnapBiConnection $connection, string $path, array $body): array
    {
        $token = $this->fetchAccessToken($connection);
        $timestamp = $this->signature->formatTimestamp();
        $externalId = $this->signature->generateExternalId();
        $rawBody = $this->signature->serializeOutboundBody($body);
        $signature = $this->signature->signServiceSignature(
            'POST',
            $path,
            $token,
            $rawBody,
            $timestamp,
            (string) $connection->client_secret_encrypted,
        );
        $target = $this->urlValidator->validate($this->resolveUrl($connection, $path));
        $response = $this->send($target, $rawBody, [
            'X-TIMESTAMP' => $timestamp,
            'X-SIGNATURE' => $signature,
            'X-PARTNER-ID' => (string) $connection->partner_id,
            'X-EXTERNAL-ID' => $externalId,
            'CHANNEL-ID' => (string) $connection->channel_id,
            'Authorization' => 'Bearer ' . $token,
        ]);

        return $this->decodeResponse($response);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function send(ValidatedWebhookTarget $target, string $rawBody, array $headers): Response
    {
        $curlOptions = [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_MAXREDIRS => 0,
        ];
        $resolveEntry = $target->curlResolveEntry();

        if ($resolveEntry !== null) {
            $curlOptions[CURLOPT_RESOLVE] = [$resolveEntry];
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(5)
                ->acceptJson()
                ->withBody($rawBody, 'application/json')
                ->withHeaders($headers)
                ->withOptions(['allow_redirects' => false, 'curl' => $curlOptions])
                ->post($target->url);
        } catch (Throwable $exception) {
            report($exception);

            throw ApiErrorException::translated(502, 'snap_bi.transport_error', 'snap_bi.transport_error');
        }

        if (! $response->successful()) {
            throw ApiErrorException::translated(
                502,
                'snap_bi.upstream_error',
                'snap_bi.upstream_error',
                ['status' => (string) $response->status()],
            );
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeResponse(Response $response): array
    {
        $payload = $response->json();

        if (! is_array($payload)) {
            throw ApiErrorException::translated(502, 'snap_bi.invalid_response', 'snap_bi.invalid_response');
        }

        $responseCode = $payload['responseCode'] ?? null;

        if ($responseCode !== null && $responseCode !== '') {
            if (! is_string($responseCode) && ! is_int($responseCode)) {
                throw ApiErrorException::translated(502, 'snap_bi.invalid_response', 'snap_bi.invalid_response');
            }

            if (! str_starts_with((string) $responseCode, '200')) {
                throw ApiErrorException::translated(
                    502,
                    'snap_bi.upstream_error',
                    'snap_bi.upstream_error',
                    ['status' => (string) $responseCode],
                );
            }
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<mixed>
     */
    private function extractEntries(array $payload): array
    {
        $data = $payload['data'] ?? null;
        $candidates = [
            $payload['details'] ?? null,
            $payload['transactions'] ?? null,
            $payload['records'] ?? null,
            is_array($data) ? ($data['details'] ?? $data['transactions'] ?? null) : null,
            is_array($data) && array_is_list($data) ? $data : null,
        ];

        foreach ($candidates as $candidate) {
            if (is_array($candidate)) {
                return array_values($candidate);
            }
        }

        return [];
    }

    /**
     * @return array{
     *     transaction_date: string,
     *     value_date: string|null,
     *     reference_number: string|null,
     *     description: string,
     *     debit_amount: string,
     *     credit_amount: string,
     *     running_balance: string|null
     * }
     */
    private function normalizeEntry(mixed $entry): array
    {
        if (! is_array($entry)) {
            throw $this->invalidResponse();
        }

        $transactionDate = $this->normalizeDate(
            $entry['transactionDate'] ?? $entry['transaction_date'] ?? $entry['date'] ?? null,
            required: true,
        );
        $valueDate = $this->normalizeDate(
            $entry['valueDate'] ?? $entry['value_date'] ?? null,
            required: false,
        );
        $reference = $entry['referenceNumber'] ?? $entry['reference_number'] ?? $entry['reference'] ?? null;
        $referenceNumber = is_scalar($reference) ? trim((string) $reference) : '';
        $description = $entry['description'] ?? $entry['remark'] ?? $entry['narrative'] ?? '';
        $balance = $entry['runningBalance'] ?? $entry['running_balance'] ?? $entry['balance'] ?? null;

        return [
            'transaction_date' => (string) $transactionDate,
            'value_date' => $valueDate,
            'reference_number' => $referenceNumber !== ''
                ? Str::limit($referenceNumber, 120, '')
                : null,
            'description' => is_scalar($description) ? trim((string) $description) : '',
            'debit_amount' => $this->normalizeMoney($entry['debitAmount'] ?? $entry['debit_amount'] ?? $entry['debit'] ?? null),
            'credit_amount' => $this->normalizeMoney($entry['creditAmount'] ?? $entry['credit_amount'] ?? $entry['credit'] ?? null),
            'running_balance' => $balance === null || $balance === '' ? null : $this->normalizeMoney($balance),
        ];
    }

    private function normalizeDate(mixed $value, bool $required): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            if ($required) {
                throw $this->invalidResponse();
            }

            return null;
        }

        if (! is_string($value) && ! is_int($value)) {
            throw $this->invalidResponse();
        }

        try {
            return CarbonImmutable::parse((string) $value)->toDateString();
        } catch (Throwable) {
            throw $this->invalidResponse();
        }
    }

    private function normalizeMoney(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }

        if (is_int($value)) {
            return bcadd((string) $value, '0', 2);
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw $this->invalidResponse();
            }

            return bcadd(sprintf('%.2F', $value), '0', 2);
        }

        if (is_string($value)) {
            $normalized = str_replace(',', '', trim($value));

            if ($normalized === '') {
                return '0.00';
            }

            if (preg_match('/\A-?\d+(?:\.\d+)?\z/', $normalized) !== 1) {
                throw $this->invalidResponse();
            }

            return bcadd($normalized, '0', 2);
        }

        throw $this->invalidResponse();
    }

    private function resolveUrl(SnapBiConnection $connection, string $path): string
    {
        $base = rtrim(trim((string) $connection->base_url), '/');

        return $base . '/' . ltrim($path, '/');
    }

    private function tokenCacheKey(SnapBiConnection $connection): string
    {
        return "snap_bi:b2b_token:{$connection->company_id}:{$connection->id}";
    }

    private function assertActive(SnapBiConnection $connection): void
    {
        if (! $connection->is_active) {
            throw ApiErrorException::translated(
                422,
                'snap_bi.connection_inactive',
                'snap_bi.connection_inactive',
            );
        }
    }

    private function invalidResponse(): ApiErrorException
    {
        return ApiErrorException::translated(502, 'snap_bi.invalid_response', 'snap_bi.invalid_response');
    }
}
