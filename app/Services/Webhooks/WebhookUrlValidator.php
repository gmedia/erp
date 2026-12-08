<?php

namespace App\Services\Webhooks;

use App\Exceptions\ApiErrorException;

/**
 * Guard SSRF + DNS-rebinding untuk URL webhook (T4E-PR2, #1091).
 *
 * Dipanggil saat create/update endpoint DAN tepat sebelum setiap percobaan kirim. Aturan:
 * - skema `https` (port 443); `http` (port 80) hanya bila `webhooks.allow_insecure_http` true;
 * - tanpa kredensial di URL; port selain 443/80 ditolak;
 * - seluruh A + AAAA di-resolve dan SETIAP IP diperiksa terhadap deny-list biner/CIDR; alamat
 *   IPv4-mapped (`::ffff:a.b.c.d` maupun bentuk heks), NAT64 dan 6to4 dibuka lalu diperiksa ulang
 *   sebagai IPv4;
 * - mengembalikan IP tervalidasi untuk di-pin lewat `CURLOPT_RESOLVE`.
 */
class WebhookUrlValidator
{
    public const MAX_URL_LENGTH = 500;

    /** @var list<string> */
    private const DENIED_V4 = [
        '0.0.0.0/8',        // unspecified / "this network"
        '10.0.0.0/8',       // RFC1918
        '100.64.0.0/10',    // CGNAT
        '127.0.0.0/8',      // loopback
        '169.254.0.0/16',   // link-local + metadata cloud
        '172.16.0.0/12',    // RFC1918
        '192.0.0.0/24',     // IETF protocol assignments
        '192.0.2.0/24',     // dokumentasi TEST-NET-1
        '192.88.99.0/24',   // 6to4 relay anycast (deprecated)
        '192.168.0.0/16',   // RFC1918
        '198.18.0.0/15',    // benchmarking
        '198.51.100.0/24',  // dokumentasi TEST-NET-2
        '203.0.113.0/24',   // dokumentasi TEST-NET-3
        '224.0.0.0/4',      // multicast
        '240.0.0.0/4',      // reserved + broadcast
    ];

    /** @var list<string> */
    private const DENIED_V6 = [
        '::/96',            // unspecified (::/128), loopback (::1/128), IPv4-compatible
        '::ffff:0:0:0/96',  // SIIT IPv4-translated
        '64:ff9b:1::/48',   // NAT64 local-use
        '100::/64',         // discard-only
        '2001::/32',        // Teredo
        '2001:2::/48',      // benchmarking
        '2001:10::/28',     // ORCHID (deprecated)
        '2001:20::/28',     // ORCHIDv2
        '2001:db8::/32',    // dokumentasi
        'fc00::/7',         // ULA
        'fe80::/10',        // link-local
        'fec0::/10',        // site-local (deprecated)
        'ff00::/8',         // multicast
    ];

    public function __construct(private readonly WebhookDnsResolver $resolver) {}

    /**
     * @throws ApiErrorException 422 dengan error_code `webhook.url_*`
     */
    public function validate(string $url): ValidatedWebhookTarget
    {
        if (strlen($url) > self::MAX_URL_LENGTH || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            throw $this->reject('url_invalid');
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'])) {
            throw $this->reject('url_invalid');
        }

        // Skema diperiksa sebelum host: `file:///x` tidak punya host tetapi tetap "skema tidak diizinkan".
        $scheme = strtolower($parts['scheme']);
        $this->assertScheme($scheme);

        if (! isset($parts['host'])) {
            throw $this->reject('url_invalid');
        }

        // Authority dengan `@` (termasuk `https://@host/` yang kosong) tidak pernah diterima.
        if (isset($parts['user']) || isset($parts['pass']) || preg_match('~\A[a-z][a-z0-9+.-]*://[^/?#]*@~i', $url) === 1) {
            throw $this->reject('url_credentials_not_allowed');
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        if ($port !== ($scheme === 'https' ? 443 : 80)) {
            throw $this->reject('url_port_not_allowed');
        }

        $host = $this->normalizeHost($parts['host']);
        $addresses = $this->resolveAddresses($host);

        foreach ($addresses as $address) {
            if ($this->isDeniedAddress($address)) {
                throw $this->reject('url_ip_not_allowed');
            }
        }

        return new ValidatedWebhookTarget($url, $scheme, $host, $port, $addresses[0]);
    }

    /**
     * True bila alamat (IPv4/IPv6, termasuk bentuk terbungkus) termasuk rentang terlarang.
     * Alamat yang tidak dapat diurai dianggap terlarang (fail closed).
     */
    public function isDeniedAddress(string $address): bool
    {
        $binary = @inet_pton($address);

        if ($binary === false) {
            return true;
        }

        return $this->isDeniedBinary($binary);
    }

    private function assertScheme(string $scheme): void
    {
        if ($scheme === 'https') {
            return;
        }

        if ($scheme === 'http' && config('webhooks.allow_insecure_http', false) === true) {
            return;
        }

        throw $this->reject('url_scheme_not_allowed');
    }

    private function normalizeHost(string $rawHost): string
    {
        $host = strtolower(trim($rawHost));

        // Titik penutup (FQDN absolut) ditolak: `curlResolveEntry()` dan cURL memperlakukan `host.` berbeda.
        if ($host === '' || str_ends_with($host, '.')) {
            throw $this->reject('url_invalid');
        }

        // Kurung hanya dikupas bila isinya benar-benar literal IPv6.
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $inner = substr($host, 1, -1);

            if (filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw $this->reject('url_invalid');
            }

            return $inner;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }

        // Notasi IP non-baku (desimal/oktal/heks mis. 2130706433, 0x7f.1) tidak pernah diterima.
        if (preg_match('/\A(0x[0-9a-f]+|\d+)(\.(0x[0-9a-f]+|\d+))*\z/', $host) === 1) {
            throw $this->reject('url_invalid');
        }

        if (preg_match('/\A[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*\z/', $host) !== 1) {
            throw $this->reject('url_invalid');
        }

        return $host;
    }

    /**
     * @return non-empty-list<string>
     */
    private function resolveAddresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $addresses = array_values(array_unique($this->resolver->resolve($host)));

        if ($addresses === []) {
            throw $this->reject('url_host_unresolvable');
        }

        return $addresses;
    }

    private function isDeniedBinary(string $binary): bool
    {
        if (strlen($binary) === 4) {
            return $this->matchesAny($binary, self::DENIED_V4);
        }

        if (strlen($binary) !== 16) {
            return true;
        }

        $embedded = $this->embeddedIpv4($binary);

        if ($embedded !== null && $this->matchesAny($embedded, self::DENIED_V4)) {
            return true;
        }

        return $this->matchesAny($binary, self::DENIED_V6);
    }

    /**
     * IPv4 yang dibungkus dalam IPv6: IPv4-mapped `::ffff:0:0/96`, NAT64 `64:ff9b::/96`, 6to4 `2002::/16`.
     */
    private function embeddedIpv4(string $binary): ?string
    {
        if ($this->cidrMatch($binary, '::ffff:0:0', 96) || $this->cidrMatch($binary, '64:ff9b::', 96)) {
            return substr($binary, 12, 4);
        }

        if ($this->cidrMatch($binary, '2002::', 16)) {
            return substr($binary, 2, 4);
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

    private function reject(string $reason): ApiErrorException
    {
        return ApiErrorException::translated(422, 'webhook.' . $reason, 'webhook.' . $reason);
    }
}
