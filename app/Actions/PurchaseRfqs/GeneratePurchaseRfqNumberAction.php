<?php

namespace App\Actions\PurchaseRfqs;

use App\Models\PurchaseRfq;
use Carbon\CarbonInterface;

/**
 * Nomor RFQ otomatis `RFQ-YYYY-NNNN` per perusahaan.
 */
class GeneratePurchaseRfqNumberAction
{
    public function execute(int $companyId, ?CarbonInterface $date = null): string
    {
        $moment = $date ?? now();
        $prefix = 'RFQ-' . $moment->format('Y') . '-';

        $lastSequence = PurchaseRfq::withTrashed()
            ->where('company_id', $companyId)
            ->where('number', 'like', $prefix . '%')
            ->pluck('number')
            ->map(fn (mixed $value): int => (int) substr((string) $value, strlen($prefix)))
            ->max() ?? 0;

        return $prefix . str_pad((string) ($lastSequence + 1), 4, '0', STR_PAD_LEFT);
    }
}
