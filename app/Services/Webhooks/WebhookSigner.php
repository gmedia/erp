<?php

namespace App\Services\Webhooks;

use App\Models\WebhookEndpoint;
use RuntimeException;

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
        if (trim($secret) === '') {
            throw new RuntimeException('webhook_signing_secret_unavailable');
        }

        return hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    public function signatureHeader(WebhookEndpoint $endpoint, int $timestamp, string $body): string
    {
        $secret = $endpoint->signing_secret;

        // Fail closed: ciphertext rusak (decrypt gagal) tidak boleh menghasilkan tanda tangan berkunci "".
        if (! is_string($secret) || trim($secret) === '') {
            throw new RuntimeException('webhook_signing_secret_unavailable');
        }

        $header = 't=' . $timestamp . ',v1=' . $this->sign($secret, $timestamp, $body);

        if ($endpoint->hasActivePreviousSecret()) {
            $previous = $endpoint->previous_secret;

            if (! is_string($previous) || trim($previous) === '') {
                throw new RuntimeException('webhook_signing_secret_unavailable');
            }

            $header .= ',v1=' . $this->sign($previous, $timestamp, $body);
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
