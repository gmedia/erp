<?php

namespace App\Services\Banking\SnapBi;

use App\Exceptions\ApiErrorException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use JsonException;
use OpenSSLAsymmetricKey;
use Throwable;

/**
 * Penandatangan kriptografis SNAP BI v1.0/v1.1 (T7B2-PR2, #1621).
 *
 * - Token B2B: RSA-SHA256 atas `clientId|timestamp`.
 * - Layanan keluar: HMAC-SHA512 atas `METHOD:canonicalRelativeUrl:accessToken:sha256(minifiedBody):timestamp`.
 * - Verifikasi masuk mendukung `asymmetric_rsa` (webhook bank) dan `symmetric_hmac` (rahasia bersama).
 * - Body JSON di-minify dengan `stdClass` agar `{}` tidak berubah menjadi `[]`.
 */
class SnapBiSignatureService
{
    public const TIMESTAMP_SKEW_SECONDS = 300;

    private const TIMESTAMP_PATTERN = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/';

    private const EXTERNAL_ID_PATTERN = '/\A\d{1,36}\z/';

    public function formatTimestamp(?CarbonInterface $now = null): string
    {
        return ($now ?? now())->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    public function generateExternalId(): string
    {
        return (string) random_int(100000000000000, 999999999999999);
    }

    public function assertValidExternalId(string $externalId): void
    {
        if (preg_match(self::EXTERNAL_ID_PATTERN, $externalId) !== 1) {
            throw ApiErrorException::translated(
                422,
                'snap_bi.invalid_external_id',
                'snap_bi.invalid_external_id',
            );
        }
    }

    public function assertValidTimestamp(string $timestamp, ?CarbonInterface $now = null): void
    {
        if (preg_match(self::TIMESTAMP_PATTERN, $timestamp) !== 1) {
            throw $this->invalidTimestamp();
        }

        try {
            $parsed = CarbonImmutable::parse($timestamp);
        } catch (Throwable) {
            throw $this->invalidTimestamp();
        }

        $reference = ($now ?? now())->toDateTimeImmutable();
        $skew = abs((float) $reference->format('U.u') - (float) $parsed->format('U.u'));

        if ($skew > (float) self::TIMESTAMP_SKEW_SECONDS) {
            throw $this->invalidTimestamp();
        }
    }

    public function assertValidPrivateKey(string $privateKeyPem): void
    {
        $this->privateKeyResource($privateKeyPem);
    }

    public function signB2bToken(string $clientId, string $timestamp, string $privateKeyPem): string
    {
        $key = $this->privateKeyResource($privateKeyPem);
        $signature = '';

        if (! openssl_sign($clientId . '|' . $timestamp, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw $this->invalidPrivateKey();
        }

        return base64_encode($signature);
    }

    public function serializeOutboundBody(array|object|null $body): string
    {
        if ($body === null) {
            return '';
        }

        $payload = $body === [] ? (object) [] : $body;

        return json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }

    public function minifyJson(string $rawBody): string
    {
        if (trim($rawBody) === '') {
            return '';
        }

        // Decode sebagai stdClass (bukan array asosiatif) supaya `{}` tetap `{}` dan tidak menjadi `[]`.
        $decoded = json_decode($rawBody, false, 512, JSON_THROW_ON_ERROR);

        return json_encode(
            $decoded,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }

    public function canonicalizeRelativeUrl(string $relativeUrl): string
    {
        $queryPosition = strpos($relativeUrl, '?');
        $path = $queryPosition === false ? $relativeUrl : substr($relativeUrl, 0, $queryPosition);
        $query = $queryPosition === false ? '' : substr($relativeUrl, $queryPosition + 1);
        $canonicalPath = '/' . ltrim($path, '/');

        if ($query === '') {
            return $canonicalPath;
        }

        $pairs = [];

        foreach (explode('&', $query) as $segment) {
            if ($segment === '') {
                continue;
            }

            [$rawKey, $rawValue] = array_pad(explode('=', $segment, 2), 2, '');
            $pairs[] = [
                rawurlencode(rawurldecode($rawKey)),
                rawurlencode(rawurldecode($rawValue)),
            ];
        }

        if ($pairs === []) {
            return $canonicalPath;
        }

        usort($pairs, static function (array $left, array $right): int {
            return strcmp($left[0], $right[0]) ?: strcmp($left[1], $right[1]);
        });

        $canonicalQuery = implode('&', array_map(
            static fn (array $pair): string => $pair[0] . '=' . $pair[1],
            $pairs,
        ));

        return $canonicalPath . '?' . $canonicalQuery;
    }

    public function buildServiceStringToSign(
        string $method,
        string $relativeUrl,
        string $accessToken,
        string $minifiedBody,
        string $timestamp,
    ): string {
        return implode(':', [
            strtoupper($method),
            $this->canonicalizeRelativeUrl($relativeUrl),
            $accessToken,
            strtolower(hash('sha256', $minifiedBody)),
            $timestamp,
        ]);
    }

    public function signServiceSignature(
        string $method,
        string $relativeUrl,
        string $accessToken,
        string $minifiedBody,
        string $timestamp,
        string $clientSecret,
    ): string {
        $stringToSign = $this->buildServiceStringToSign(
            $method,
            $relativeUrl,
            $accessToken,
            $minifiedBody,
            $timestamp,
        );

        return base64_encode(hash_hmac('sha512', $stringToSign, $clientSecret, true));
    }

    public function verifyInboundRequest(
        string $mode,
        string $method,
        string $relativeUrl,
        string $rawBody,
        string $timestamp,
        string $signature,
        ?string $accessToken,
        ?string $rsaPublicKeyPem,
        ?string $clientSecret,
    ): bool {
        $this->assertValidTimestamp($timestamp);

        try {
            $minifiedBody = $this->minifyJson($rawBody);
        } catch (JsonException) {
            return false;
        }

        $stringToSign = $this->buildServiceStringToSign(
            $method,
            $relativeUrl,
            $accessToken ?? '',
            $minifiedBody,
            $timestamp,
        );

        if ($mode === 'symmetric_hmac') {
            if ($clientSecret === null || $clientSecret === '') {
                return false;
            }

            $expected = base64_encode(hash_hmac('sha512', $stringToSign, $clientSecret, true));

            return hash_equals($expected, $signature);
        }

        if ($mode === 'asymmetric_rsa') {
            if ($rsaPublicKeyPem === null || trim($rsaPublicKeyPem) === '') {
                return false;
            }

            $decodedSignature = base64_decode($signature, true);

            if ($decodedSignature === false) {
                return false;
            }

            $publicKey = @openssl_pkey_get_public($rsaPublicKeyPem);

            if ($publicKey === false) {
                return false;
            }

            return openssl_verify($stringToSign, $decodedSignature, $publicKey, OPENSSL_ALGO_SHA256) === 1;
        }

        return false;
    }

    private function privateKeyResource(string $privateKeyPem): OpenSSLAsymmetricKey
    {
        $key = @openssl_pkey_get_private($privateKeyPem);

        if ($key === false) {
            throw $this->invalidPrivateKey();
        }

        $details = openssl_pkey_get_details($key);

        if (
            $details === false
            || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
            || (int) ($details['bits'] ?? 0) < 2048
        ) {
            throw $this->invalidPrivateKey();
        }

        return $key;
    }

    private function invalidPrivateKey(): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'snap_bi.invalid_private_key',
            'snap_bi.invalid_private_key',
        );
    }

    private function invalidTimestamp(): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'snap_bi.invalid_timestamp',
            'snap_bi.invalid_timestamp',
        );
    }
}
