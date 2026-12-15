<?php

namespace App\Http\Resources\Marketplace;

use App\Models\MarketplaceSyncLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Log sinkronisasi marketplace (T6C-MKT-PR3, #1462).
 *
 * @property MarketplaceSyncLog $resource
 *
 * @mixin MarketplaceSyncLog
 */
class MarketplaceSyncLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $log = $this->resource;

        return [
            'id' => $log->id,
            'marketplace_connection_id' => $log->marketplace_connection_id,
            'direction' => $log->direction,
            'entity_type' => $log->entity_type,
            'entity_id' => $log->entity_id,
            'status' => $log->status,
            'message' => $log->message,
            'payload' => $log->payload,
            'created_at' => $log->created_at->toIso8601String(),
        ];
    }
}
