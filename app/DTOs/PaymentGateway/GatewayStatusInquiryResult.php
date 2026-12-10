<?php

declare(strict_types=1);

namespace App\DTOs\PaymentGateway;

use Carbon\CarbonInterface;

/**
 * Status kanonis hasil inkuiri server-to-server. Nominal berupa string desimal (BCMath).
 */
readonly class GatewayStatusInquiryResult
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_FAILED = 'failed';

    public function __construct(
        public string $status,
        public string $paidGrossAmount = '0.00',
        public string $gatewayFeeAmount = '0.00',
        public ?string $providerTransactionId = null,
        public ?CarbonInterface $paidAt = null,
    ) {}
}
