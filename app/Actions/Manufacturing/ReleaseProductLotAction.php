<?php

namespace App\Actions\Manufacturing;

use App\Actions\Manufacturing\Concerns\TransitionsProductLotStatus;
use App\Models\ProductLot;

/**
 * Rilis lot dari karantina (T6B-PR4, #1335): `quarantine -> active`.
 */
class ReleaseProductLotAction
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
            ProductLot::STATUS_ACTIVE,
            $inspectionId,
            $reason,
            $userId,
        );
    }
}
