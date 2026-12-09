<?php

namespace App\Services\Assistant\Llm;

/**
 * Memvalidasi base_url penyedia LLM sebelum request HTTP apa pun dikirim.
 *
 * Aturan:
 * - Skema wajib http/https.
 * - allow_cloud = false: hanya loopback, RFC1918, ULA, atau hostname
 *   internal tanpa titik (mis. `llm`, `ollama` di jaringan Docker).
 * - allow_cloud = true: host publik HTTPS diizinkan (HTTP lokal/privat tetap).
 */
class AssistantUrlGuard
{
    /**
     * Resolver DNS yang dapat di-override (mis. oleh test). Mengembalikan daftar IP hasil resolve.
     *
     * @var (callable(string): list<string>)|null
     */
    private static $resolver = null;

    /**
     * @param  (callable(string): list<string>)|null  $resolver
     */
    public static function useResolver(?callable $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * @throws LlmClientException
     */
    public function assertAllowed(string $baseUrl, bool $allowCloud): void
    {
        $parts = parse_url(trim($baseUrl));

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new LlmClientException(LlmClientException::INVALID_URL, 'Base URL asisten tidak valid.');
        }

        // Userinfo & backslash ditafsirkan berbeda oleh parser PHP vs cURL (smuggling host): tolak (CWE-918).
        if (isset($parts['user']) || isset($parts['pass']) || str_contains($baseUrl, '\\')) {
            throw new LlmClientException(LlmClientException::INVALID_URL, 'Base URL asisten tidak valid.');
        }

        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new LlmClientException(LlmClientException::INVALID_URL, 'Skema base URL asisten harus http atau https.');
        }

        // Trailing dot (FQDN absolut) dinormalkan agar `metadata.google.internal.` tidak lolos daftar blokir.
        $host = rtrim(strtolower(trim($parts['host'], '[]')), '.');
        if ($host === '') {
            throw new LlmClientException(LlmClientException::INVALID_URL, 'Base URL asisten tidak valid.');
        }

        $isIpLiteral = filter_var($host, FILTER_VALIDATE_IP) !== false;

        // `%` (zone id IPv6 / percent-encoding) dan `:` di luar literal IPv6 valid ditolak.
        if (str_contains($host, '%') || (str_contains($host, ':') && ! $isIpLiteral)) {
            throw new LlmClientException(LlmClientException::INVALID_URL, 'Base URL asisten tidak valid.');
        }

        // Dotted IPv4 non-kanonik (oktal, hex, kurang dari 4 oktet) di-resolve curl sebagai IPv4: tolak.
        if (! $isIpLiteral && $this->isNonCanonicalIpv4($host)) {
            throw new LlmClientException(LlmClientException::INVALID_URL, 'Base URL asisten tidak valid.');
        }

        // Host numerik/hex tanpa titik (mis. `2852039166`, `0xa9fea9fe`) di-resolve curl sebagai IPv4:
        // bukan nama layanan Docker, tolak agar tidak melewati blokir link-local.
        if (preg_match('/^(0x[0-9a-f]+|\d+)$/i', $host) === 1) {
            throw new LlmClientException(LlmClientException::INVALID_URL, 'Base URL asisten tidak valid.');
        }

        // Metadata cloud & link-local (169.254.0.0/16, fe80::/10) selalu diblokir, apa pun allow_cloud (#1180).
        if ($isIpLiteral && $this->isLinkLocal($host)) {
            throw new LlmClientException(
                LlmClientException::CLOUD_DISABLED,
                'Host asisten link-local/metadata tidak diizinkan.',
            );
        }

        // Hostname metadata cloud selalu diblokir tanpa syarat (apa pun allow_cloud maupun skema).
        if (in_array($host, ['metadata', 'metadata.google.internal', 'metadata.goog'], true)) {
            throw new LlmClientException(
                LlmClientException::CLOUD_DISABLED,
                'Host asisten link-local/metadata tidak diizinkan.',
            );
        }

        if (! $isIpLiteral) {
            $this->assertResolvedNotLinkLocal($host);
        }

        if ($this->isPrivateOrLocal($host)) {
            return;
        }

        if ($allowCloud && $scheme === 'https') {
            return;
        }

        throw new LlmClientException(
            LlmClientException::CLOUD_DISABLED,
            'Host asisten bukan host lokal/privat dan layanan cloud dinonaktifkan.',
        );
    }

    /**
     * Hostname yang seluruh segmennya numerik/hex tetapi bukan IPv4 kanonik (4 oktet desimal tanpa leading zero).
     */
    private function isNonCanonicalIpv4(string $host): bool
    {
        $segments = explode('.', $host);

        foreach ($segments as $segment) {
            if (preg_match('/^(0x[0-9a-f]*|\d+)$/i', $segment) !== 1) {
                return false;
            }
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false;
    }

    /**
     * Tolak hostname yang ter-resolve ke alamat link-local/metadata (DNS rebinding sederhana). Kegagalan
     * resolve tidak memblokir di sini; request HTTP akan gagal sendiri bila host tidak ada.
     */
    private function assertResolvedNotLinkLocal(string $host): void
    {
        foreach ($this->resolveHost($host) as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false && $this->isLinkLocal($ip)) {
                throw new LlmClientException(
                    LlmClientException::CLOUD_DISABLED,
                    'Host asisten link-local/metadata tidak diizinkan.',
                );
            }
        }
    }

    /**
     * @return list<string>
     */
    private function resolveHost(string $host): array
    {
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return [];
        }

        if (self::$resolver !== null) {
            return (self::$resolver)($host);
        }

        // Test offline tidak boleh bergantung pada DNS; resolver eksplisit tetap dipakai bila di-set.
        if (app()->runningUnitTests()) {
            return [];
        }

        // FQDN dikunci dengan satu titik belakang; host satu label dibiarkan agar search domain tetap berlaku.
        $queryHost = str_contains($host, '.') ? $host . '.' : $host;
        $records = @dns_get_record($queryHost, DNS_A | DNS_AAAA);
        $ips = [];

        // gethostbynamel mengikuti resolver sistem (termasuk /etc/hosts) seperti yang dipakai cURL.
        $ipv4 = @gethostbynamel($host);
        foreach (is_array($ipv4) ? $ipv4 : [] as $ip) {
            $ips[] = $ip;
        }

        foreach (is_array($records) ? $records : [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($ip)) {
                $ips[] = $ip;
            }
        }

        return $ips;
    }

    private function isLinkLocal(string $ip): bool
    {
        $packed = inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 16) {
            // IPv4-mapped (::ffff:a.b.c.d): periksa alamat IPv4 di dalamnya.
            if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
                return ord($packed[12]) === 169 && ord($packed[13]) === 254;
            }

            // fe80::/10
            return ord($packed[0]) === 0xFE && (ord($packed[1]) & 0xC0) === 0x80;
        }

        // 169.254.0.0/16
        return ord($packed[0]) === 169 && ord($packed[1]) === 254;
    }

    private function isPrivateOrLocal(string $host): bool
    {
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $this->isPrivateIp($host);
        }

        // Hostname tanpa titik (mis. `llm`, `ollama`) = nama layanan Docker internal. Hanya label RFC 1123
        // valid; `metadata` (alias metadata GCP) diblokir eksplisit.
        return ! str_contains($host, '.')
            && $host !== 'metadata'
            && preg_match('/^[a-z0-9](?:[a-z0-9_-]{0,61}[a-z0-9])?$/', $host) === 1;
    }

    private function isPrivateIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($ip);

            if ($packed === false) {
                return false;
            }

            if ($ip === '::1') {
                return true;
            }

            $first = ord($packed[0]);

            // fc00::/7 (ULA). Link-local fe80::/10 sudah ditolak lebih awal di assertAllowed().
            return ($first & 0xFE) === 0xFC;
        }

        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) === false;
    }
}
