<?php

declare(strict_types=1);

namespace App\DTOs\PaymentGateway;

use Carbon\CarbonInterface;

/**
 * Hasil pembuatan instruksi pembayaran di penyedia. `presentation` memuat nomor VA,
 * string QRIS mentah, atau URL pembayaran; disimpan ke `payment_intents.presentation_payload`.
 */
readonly class GatewayIntentResult
{
    /**
     * @param  array<string, mixed>  $presentation
     */
    public function __construct(
        public string $providerIntentId,
        public array $presentation,
        public ?CarbonInterface $expiresAt = null,
    ) {}
}
