<?php

declare(strict_types=1);

namespace App\Exceptions\PaymentGateway;

use RuntimeException;

/**
 * Dilempar driver saat tanda tangan/token webhook tidak valid. Pesan bersifat
 * internal (untuk log) dan tidak boleh dipantulkan ke pemanggil webhook.
 */
class WebhookSignatureException extends RuntimeException
{
    public static function invalid(string $reason = 'Webhook signature verification failed.'): self
    {
        return new self($reason);
    }
}
