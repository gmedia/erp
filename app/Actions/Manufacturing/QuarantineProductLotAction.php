<?php

namespace App\Actions\Manufacturing;

use App\Actions\Manufacturing\Concerns\TransitionsProductLotStatus;
use App\Models\ProductLot;

/**
 * Karantina lot produk (T6B-PR4, #1335): `active -> quarantine`.
 *
 * Hanya lot aktif yang dapat dikarantina; lot terminal `rejected` immutable.
 */
class QuarantineProductLotAction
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
            ProductLot::STATUS_ACTIVE,
            ProductLot::STATUS_QUARANTINE,
            $inspectionId,
            $reason,
            $userId,
        );
    }
}
