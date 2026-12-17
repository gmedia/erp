<?php

namespace App\Services\ApOcr;

use App\Exceptions\ApiErrorException;
use Closure;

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
        $this->dnsResolver = $dnsResolver ?? static fn (string $host): array => self::systemResolve($host);
    }

    /**
     * @return list<string>
     */
    private static function systemResolve(string $host): array
    {
        $addresses = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ip']) && is_string($record['ip'])) {
                    $addresses[] = $record['ip'];
                } elseif (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        if ($addresses === []) {
            $fallback = @gethostbynamel($host);
            $addresses = is_array($fallback) ? $fallback : [];
        }

        return array_values(array_unique($addresses));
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
        $url = trim((string) config('ap_ocr.base_url', ''));
        $allowCloud = (bool) config('ap_ocr.allow_cloud', false);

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

        return [
            'url' => $url,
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
            $embedded = $this->embeddedIpv4($binary);

            if ($embedded !== null) {
                $packed = @inet_pton($embedded);

                return $packed !== false && $this->isAllowedBinary($packed, $allowCloud);
            }
        }

        return $this->isAllowedBinary($binary, $allowCloud);
    }

    private function isAllowedBinary(string $binary, bool $allowCloud): bool
    {
        if (strlen($binary) === 4) {
            if ($this->matchesAny($binary, self::ALWAYS_BLOCKED_V4)) {
                return false;
            }

            if ($allowCloud) {
                return ! $this->matchesAny($binary, self::CLOUD_DENIED_V4);
            }

            return $this->matchesAny($binary, self::ON_PREM_ALLOWED_V4);
        }

        if (strlen($binary) !== 16) {
            return false;
        }

        if ($this->matchesAny($binary, self::ALWAYS_BLOCKED_V6)) {
            return false;
        }

        if ($allowCloud) {
            return ! $this->matchesAny($binary, self::CLOUD_DENIED_V6);
        }

        return $this->matchesAny($binary, self::ON_PREM_ALLOWED_V6);
    }

    private function embeddedIpv4(string $binary): ?string
    {
        if ($this->cidrMatch($binary, '::ffff:0:0', 96) || $this->cidrMatch($binary, '64:ff9b::', 96)) {
            $packed = substr($binary, 12, 4);
            $ip = inet_ntop($packed);

            return is_string($ip) ? $ip : null;
        }

        if ($this->cidrMatch($binary, '2002::', 16)) {
            $packed = substr($binary, 2, 4);
            $ip = inet_ntop($packed);

            return is_string($ip) ? $ip : null;
        }

        if ($this->cidrMatch($binary, '::', 96)) {
            $packed = substr($binary, 12, 4);

            if ($packed === "\0\0\0\0" || $packed === "\0\0\0\1") {
                return null;
            }

            $ip = inet_ntop($packed);

            return is_string($ip) ? $ip : null;
        }

        return null;
    }

    /**
     * @param  list<string>  $cidrs
     */
    private function matchesAny(string $binary, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            [$base, $bits] = explode('/', $cidr, 2);

            if ($this->cidrMatch($binary, $base, (int) $bits)) {
                return true;
            }
        }

        return false;
    }

    private function cidrMatch(string $binary, string $base, int $bits): bool
    {
        $baseBinary = inet_pton($base);

        if ($baseBinary === false || strlen($baseBinary) !== strlen($binary)) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);

        if ($fullBytes > 0 && substr($binary, 0, $fullBytes) !== substr($baseBinary, 0, $fullBytes)) {
            return false;
        }

        $remainder = $bits % 8;

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($binary[$fullBytes]) & $mask) === (ord($baseBinary[$fullBytes]) & $mask);
    }

    private function reject(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'ap_ocr.endpoint_not_allowed', 'ap_ocr.endpoint_not_allowed');
    }
}
