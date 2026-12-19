<?php

namespace App\Services\ApOcr;

use App\Exceptions\ApiErrorException;
use App\Services\Webhooks\SystemWebhookDnsResolver;
use Closure;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Guard URL endpoint AP OCR on-premise/cloud (T8A-PR3a, #1646).
 *
 * - `base_url` dan `allow_cloud` hanya dibaca dari `config('ap_ocr.*')`; tidak ada override
 *   dari input pengguna/request.
 * - Mode on-premise (`allow_cloud=false`) mengizinkan http/https hanya untuk loopback,
 *   RFC1918, dan IPv6 ULA. Mode cloud (`allow_cloud=true`) mewajibkan https dan menolak
 *   seluruh alamat internal/loopback/link-local/metadata.
 * - Metadata cloud dan link-local selalu diblokir, termasuk hostname `metadata*` dan
 *   `*.internal`, tanpa memandang mode.
 * - Seluruh A/AAAA di-resolve (resolver dapat diinjeksi untuk tes deterministik) dan
 *   setiap alamat wajib lolos. IP pertama di-pin lewat `CURLOPT_RESOLVE`, redirect
 *   dimatikan, dan tidak ada state statis antar-request (aman untuk Octane).
 */
final class OnPremiseEndpointUrlGuard
{
    private const MAX_URL_LENGTH = 500;

    /** @var list<string> */
    private const ALWAYS_BLOCKED_V4 = [
        '0.0.0.0/8',
        '100.64.0.0/10',
        '100.100.100.200/32',
        '169.254.0.0/16',
        '224.0.0.0/4',
        '240.0.0.0/4',
    ];

    /** @var list<string> */
    private const ALWAYS_BLOCKED_V6 = [
        '::/128',
        'fd00:ec2::254/128',
        'fe80::/10',
        'fec0::/10',
        'ff00::/8',
    ];

    /** @var list<string> */
    private const ON_PREM_ALLOWED_V4 = [
        '127.0.0.0/8',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
    ];

    /** @var list<string> */
    private const ON_PREM_ALLOWED_V6 = [
        '::1/128',
        'fc00::/7',
    ];

    /** @var list<string> */
    private const CLOUD_DENIED_V4 = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.88.99.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
    ];

    /** @var list<string> */
    private const CLOUD_DENIED_V6 = [
        '::/96',
        '::ffff:0:0:0/96',
        '64:ff9b:1::/48',
        '100::/64',
        '2001::/32',
        '2001:2::/48',
        '2001:10::/28',
        '2001:20::/28',
        '2001:8::/32',
        '2001:db8::/32',
        'fc00::/7',
        'fe80::/10',
        'fec0::/10',
        'ff00::/8',
    ];

    /** @var Closure(string): list<string> */
    private readonly Closure $dnsResolver;

    public function __construct(?Closure $dnsResolver = null)
    {
        $systemResolver = new SystemWebhookDnsResolver;

        $this->dnsResolver = $dnsResolver ?? static fn (string $host): array => $systemResolver->resolve($host);
    }

    /**
     * @return array{
     *     url: string,
     *     scheme: string,
     *     host: string,
     *     port: int,
     *     resolved_ip: string,
     *     allow_redirects: bool,
     *     curl: array<int, mixed>
     * }
     */
    public function validate(): array
    {
        return $this->validateEndpoint(
            (string) config('ap_ocr.base_url', ''),
            (bool) config('ap_ocr.allow_cloud', false),
        );
    }

    /**
     * Validate a config-driven endpoint and optionally append a clean path suffix.
     *
     * @return array{
     *     url: string,
     *     scheme: string,
     *     host: string,
     *     port: int,
     *     resolved_ip: string,
     *     allow_redirects: bool,
     *     curl: array<int, mixed>
     * }
     */
    public function validateEndpoint(string $rawUrl, bool $allowCloud = false, ?string $pathSuffix = null): array
    {
        $url = trim($rawUrl);

        if ($url === '' || strlen($url) > self::MAX_URL_LENGTH || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            throw $this->reject();
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw $this->reject();
        }

        if (isset($parts['user']) || isset($parts['pass']) || preg_match('~\A[a-z][a-z0-9+.-]*://[^/?#]*@~i', $url) === 1) {
            throw $this->reject();
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw $this->reject();
        }

        $scheme = strtolower($parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            throw $this->reject();
        }

        if ($allowCloud && $scheme !== 'https') {
            throw $this->reject();
        }

        if (preg_match('~^[a-z][a-z0-9+.-]*://(?:[^/?#@]*@)?(?:\[[^\]]+\]|[^/?#:]+):0(?:[/?#]|$)~i', $url) === 1) {
            throw $this->reject();
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);

        $host = $this->normalizeHost($parts['host']);

        if ($this->isBlockedHostname($host)) {
            throw $this->reject();
        }

        $addresses = $this->resolveAddresses($host);

        if ($addresses === []) {
            throw $this->reject();
        }

        foreach ($addresses as $address) {
            if (! $this->isAllowedAddress($address, $allowCloud)) {
                throw $this->reject();
            }
        }

        $pinnedIp = $addresses[0];
        $resolveHost = str_contains($host, ':') ? '[' . $host . ']' : $host;
        $resolveIp = str_contains($pinnedIp, ':') ? '[' . $pinnedIp . ']' : $pinnedIp;

        $suffix = '';

        if ($pathSuffix !== null && $pathSuffix !== '') {
            $normalizedSuffix = str_starts_with($pathSuffix, '/') ? $pathSuffix : '/' . $pathSuffix;

            if (
                preg_match('/\A\/[A-Za-z0-9._~\/-]*\z/', $normalizedSuffix) !== 1
                || preg_match('#(^|/)\.\.(/|$)#', $normalizedSuffix) === 1
            ) {
                throw $this->reject();
            }

            $suffix = $normalizedSuffix;
        }

        $finalUrl = $suffix === '' ? $url : rtrim($url, '/') . $suffix;

        return [
            'url' => $finalUrl,
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'resolved_ip' => $pinnedIp,
            'allow_redirects' => false,
            'curl' => [
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_PROTOCOLS => $scheme === 'https' ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
                CURLOPT_RESOLVE => ["{$resolveHost}:{$port}:{$resolveIp}"],
            ],
        ];
    }

    private function normalizeHost(string $rawHost): string
    {
        $host = strtolower(trim($rawHost));

        if ($host === '' || str_ends_with($host, '.')) {
            throw $this->reject();
        }

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $inner = substr($host, 1, -1);

            if (filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw $this->reject();
            }

            return $inner;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }

        if (preg_match('/\A(0x[0-9a-f]+|\d+)(\.(0x[0-9a-f]+|\d+))*\z/', $host) === 1) {
            throw $this->reject();
        }

        if (preg_match('/\A[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*\z/', $host) !== 1) {
            throw $this->reject();
        }

        return $host;
    }

    private function isBlockedHostname(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        $host = strtolower($host);

        if (str_starts_with($host, 'metadata')) {
            return true;
        }

        if ($host === 'internal' || str_ends_with($host, '.internal')) {
            return true;
        }

        return $host === 'instance-data' || str_starts_with($host, 'instance-data.');
    }

    /**
     * @return list<string>
     */
    private function resolveAddresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $resolved = ($this->dnsResolver)($host);

        if (! is_array($resolved)) {
            return [];
        }

        $addresses = [];

        foreach ($resolved as $address) {
            if (! is_string($address)) {
                return [];
            }

            $address = trim($address);

            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                return [];
            }

            $addresses[] = $address;
        }

        return array_values(array_unique($addresses));
    }

    private function isAllowedAddress(string $address, bool $allowCloud): bool
    {
        $binary = @inet_pton($address);

        if ($binary === false) {
            return false;
        }

        if (strlen($binary) === 16) {
            $embedded = $this->embeddedIpv4($address);

            if ($embedded !== null) {
                $address = $embedded;
                $binary = @inet_pton($embedded);

                if ($binary === false) {
                    return false;
                }
            }
        }

        if (strlen($binary) === 4) {
            if (IpUtils::checkIp($address, self::ALWAYS_BLOCKED_V4)) {
                return false;
            }

            if ($allowCloud) {
                return ! IpUtils::checkIp($address, self::CLOUD_DENIED_V4);
            }

            return IpUtils::checkIp($address, self::ON_PREM_ALLOWED_V4);
        }

        if (strlen($binary) !== 16) {
            return false;
        }

        if (IpUtils::checkIp($address, self::ALWAYS_BLOCKED_V6)) {
            return false;
        }

        if ($allowCloud) {
            return ! IpUtils::checkIp($address, self::CLOUD_DENIED_V6);
        }

        return IpUtils::checkIp($address, self::ON_PREM_ALLOWED_V6);
    }

    private function embeddedIpv4(string $address): ?string
    {
        $binary = @inet_pton($address);

        if ($binary === false || strlen($binary) !== 16) {
            return null;
        }

        if (IpUtils::checkIp($address, ['::ffff:0:0/96', '64:ff9b::/96'])) {
            $ip = inet_ntop(substr($binary, 12, 4));

            return is_string($ip) ? $ip : null;
        }

        if (IpUtils::checkIp($address, '2002::/16')) {
            $ip = inet_ntop(substr($binary, 2, 4));

            return is_string($ip) ? $ip : null;
        }

        if (IpUtils::checkIp($address, '::/96')) {
            $packed = substr($binary, 12, 4);

            if ($packed === "\0\0\0\0" || $packed === "\0\0\0\1") {
                return null;
            }

            $ip = inet_ntop($packed);

            return is_string($ip) ? $ip : null;
        }

        return null;
    }

    private function reject(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'ap_ocr.endpoint_not_allowed', 'ap_ocr.endpoint_not_allowed');
    }
}
