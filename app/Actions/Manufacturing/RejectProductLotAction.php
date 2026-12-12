<?php

namespace App\Actions\Manufacturing;

use App\Actions\Manufacturing\Concerns\TransitionsProductLotStatus;
use App\Models\ProductLot;

/**
 * Tolak lot produk (T6B-PR4, #1335): `quarantine -> rejected`.
 *
 * `rejected` adalah status terminal: lot tidak dapat dikarantina, dirilis, atau ditolak lagi.
 */
class RejectProductLotAction
{
    use TransitionsProductLotStatus;

    public function execute(
        ProductLot $lot,
        ?int $inspectionId,
        string $reason,
        ?int $userId = null,
    ): ProductLot {
        return $this->transition(
            $lot,
            ProductLot::STATUS_QUARANTINE,
            ProductLot::STATUS_REJECTED,
            $inspectionId,
            $reason,
            $userId,
        );
    }
}
