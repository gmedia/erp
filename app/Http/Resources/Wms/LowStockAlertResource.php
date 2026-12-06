<?php

namespace App\Http\Resources\Wms;

use App\Models\WarehouseReorderPoint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Baris peringatan ATP rendah. Resource menerima array hasil CheckReorderPointsAction.
 *
 * @property array<string, mixed> $resource
 */
class LowStockAlertResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var WarehouseReorderPoint $point */
        $point = $this->resource['reorder_point'];

        return array_merge(
            (new WarehouseReorderPointResource($point))->toArray($request),
            [
                'on_hand_qty' => $this->resource['on_hand_qty'],
                'reserved_qty' => $this->resource['reserved_qty'],
                'available_to_promise' => $this->resource['available_to_promise'],
                'shortfall_qty' => $this->resource['shortfall_qty'],
                'suggested_reorder_qty' => $this->resource['suggested_reorder_qty'],
            ],
        );
    }
}
