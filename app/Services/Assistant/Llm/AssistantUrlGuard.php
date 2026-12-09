<?php

namespace App\Services\Assistant\Llm;

/**
 * Memvalidasi base_url penyedia LLM sebelum request HTTP apa pun dikirim.
 *
 * Aturan:
 * - Skema wajib http/https.
 * - allow_cloud = false: hanya loopback, RFC1918, link-local, ULA, atau hostname
 *   internal tanpa titik (mis. `llm`, `ollama` di jaringan Docker).
 * - allow_cloud = true: host publik HTTPS diizinkan (HTTP lokal/privat tetap).
 */
class AssistantUrlGuard
{
    /**
     * @throws LlmClientException
     */
    public function assertAllowed(string $baseUrl, bool $allowCloud): void
    {
        $parts = parse_url(trim($baseUrl));

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new LlmClientException(LlmClientException::INVALID_URL, 'Base URL asisten tidak valid.');
        }

        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new LlmClientException(LlmClientException::INVALID_URL, 'Skema base URL asisten harus http atau https.');
        }

        $host = strtolower(trim($parts['host'], '[]'));

        // Host numerik/hex tanpa titik (mis. `2852039166`, `0xa9fea9fe`) di-resolve curl sebagai IPv4:
        // bukan nama layanan Docker, tolak agar tidak melewati blokir link-local.
        if (preg_match('/^(0x[0-9a-f]+|\d+)$/i', $host) === 1) {
            throw new LlmClientException(LlmClientException::INVALID_URL, 'Base URL asisten tidak valid.');
        }

        // Metadata cloud & link-local (169.254.0.0/16, fe80::/10) selalu diblokir, apa pun allow_cloud (#1180).
        if (filter_var($host, FILTER_VALIDATE_IP) !== false && $this->isLinkLocal($host)) {
            throw new LlmClientException(
                LlmClientException::CLOUD_DISABLED,
                'Host asisten link-local/metadata tidak diizinkan.',
            );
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

        // Hostname tanpa titik (mis. `llm`, `ollama`) = nama layanan Docker internal.
        return ! str_contains($host, '.');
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

            // fc00::/7 (ULA) dan fe80::/10 (link-local)
            return ($first & 0xFE) === 0xFC || ($first === 0xFE && (ord($packed[1]) & 0xC0) === 0x80);
        }

        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) === false;
    }
}
