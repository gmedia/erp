<?php

namespace App\Services\Webhooks;

/**
 * Hasil validasi URL webhook: IP yang sudah lolos deny-list dan wajib di-pin pada klien HTTP
 * (`CURLOPT_RESOLVE`) agar tidak ada resolusi DNS kedua (anti DNS rebinding).
 */
final readonly class ValidatedWebhookTarget
{
    public function __construct(
        public string $url,
        public string $scheme,
        public string $host,
        public int $port,
        public string $resolvedIp,
    ) {}

    /**
     * Entri `CURLOPT_RESOLVE`: `host:port:ip` (IPv6 dalam kurung siku). `null` untuk host literal IP:
     * tidak ada resolusi DNS yang perlu di-pin (dan cURL tidak mencocokkan entri untuk host `[v6]`).
     */
    public function curlResolveEntry(): ?string
    {
        if (filter_var($this->host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }

        $ip = str_contains($this->resolvedIp, ':') ? '[' . $this->resolvedIp . ']' : $this->resolvedIp;

        return "{$this->host}:{$this->port}:{$ip}";
    }
}
