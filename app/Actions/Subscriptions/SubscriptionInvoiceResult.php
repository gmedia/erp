<?php

namespace App\Actions\Subscriptions;

use App\Models\SubscriptionBillingRecord;

/**
 * Hasil penerbitan faktur langganan: `created = false` berarti rekaman yang sudah ada dikembalikan (idempoten).
 */
final readonly class SubscriptionInvoiceResult
{
    public function __construct(
        public SubscriptionBillingRecord $record,
        public bool $created,
    ) {}
}
