<?php

declare(strict_types=1);

namespace App\DTOs\PaymentGateway;

use Carbon\CarbonInterface;

/**
 * Payload webhook yang sudah lolos verifikasi kriptografis dan dinormalisasi oleh driver.
 * `status` memakai konstanta GatewayStatusInquiryResult; nominal berupa string desimal.
 */
readonly class VerifiedWebhookPayload
{
    /**
     * @param  array<string, mixed>  $rawPayload
     */
    public function __construct(
        public string $providerEventId,
        public ?string $merchantReference,
        public ?string $providerIntentId,
        public string $status,
        public string $paidGrossAmount,
        public string $gatewayFeeAmount,
        public ?string $providerTransactionId,
        public ?CarbonInterface $paidAt,
        public array $rawPayload,
    ) {}
}
