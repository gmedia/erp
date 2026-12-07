<?php

namespace App\Services\Webhooks;

use App\Models\WebhookEndpoint;

/**
 * Tanda tangan HMAC-SHA256 webhook (T4E-PR2, #1091).
 *
 * String yang ditandatangani: "{timestamp}.{jsonBody}". Header:
 * `X-ERP-Signature: t={ts},v1={sigSekarang}[,v1={sigSebelumnya}]` — tanda tangan secret lama hanya
 * ditambahkan selama masa tenggang rotasi (`previous_secret_expires_at` di masa depan).
 */
class WebhookSigner
{
    public function sign(string $secret, int $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    public function signatureHeader(WebhookEndpoint $endpoint, int $timestamp, string $body): string
    {
        $header = 't=' . $timestamp . ',v1=' . $this->sign((string) $endpoint->signing_secret, $timestamp, $body);

        if ($endpoint->hasActivePreviousSecret()) {
            $header .= ',v1=' . $this->sign((string) $endpoint->previous_secret, $timestamp, $body);
        }

        return $header;
    }

    /**
     * @return array<string, string>
     */
    public function headers(WebhookEndpoint $endpoint, string $event, string $deliveryUlid, int $timestamp, string $body): array
    {
        return [
            'Content-Type' => 'application/json',
            'User-Agent' => 'ERP-Webhooks/1.0',
            'X-ERP-Event' => $event,
            'X-ERP-Delivery-Id' => $deliveryUlid,
            'X-ERP-Timestamp' => (string) $timestamp,
            'X-ERP-Signature' => $this->signatureHeader($endpoint, $timestamp, $body),
        ];
    }
}
