<?php

namespace App\Services\Webhooks;

/**
 * Kontrak resolusi DNS untuk guard SSRF webhook (T4E-PR2, #1091). Diinjeksikan agar tes dapat
 * mensimulasikan DNS rebinding & respons IPv4/IPv6 secara deterministik tanpa DNS sungguhan.
 */
interface WebhookDnsResolver
{
    /**
     * Seluruh alamat A + AAAA untuk $host (string IP). Kosong = host tidak ter-resolve.
     *
     * @return list<string>
     */
    public function resolve(string $host): array;
}
