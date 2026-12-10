<?php

declare(strict_types=1);

namespace App\DTOs\PaymentGateway;

use Carbon\CarbonInterface;

/**
 * Permintaan netral pembuatan instruksi pembayaran. `amount` adalah string
 * desimal 2 digit (BCMath) dan sudah termasuk surcharge pelanggan bila ada.
 */
readonly class CreatePaymentIntentInput
{
    public function __construct(
        public string $merchantReference,
        public string $amount,
        public string $currency,
        public string $channelCategory,
        public string $channelCode,
        public CarbonInterface $expiresAt,
        public string $description,
        public string $customerName,
        public ?string $customerEmail = null,
        public ?string $customerPhone = null,
    ) {}
}
