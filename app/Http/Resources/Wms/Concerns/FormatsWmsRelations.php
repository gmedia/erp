<?php

namespace App\Http\Resources\Wms\Concerns;

use App\Models\Branch;
use App\Models\Product;
use App\Models\Warehouse;

/**
 * Format relasi ringkas (branch, product, warehouse) bersama ProductLotResource dan
 * ProductSerialResource (T2B-PR3, #1014). Hanya dipakai saat relasi sudah dimuat.
 */
trait FormatsWmsRelations
{
    /**
     * @return array{id: int, name: string}|null
     */
    protected function formatBranch(?Branch $branch): ?array
    {
        return $branch === null ? null : [
            'id' => $branch->id,
            'name' => $branch->name,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function formatProduct(?Product $product, bool $withPickingStrategy = true): ?array
    {
        if ($product === null) {
            return null;
        }

        $payload = [
            'id' => $product->id,
            'code' => $product->code,
            'name' => $product->name,
            'tracking_mode' => $product->tracking_mode,
        ];

        if ($withPickingStrategy) {
            $payload['picking_strategy'] = $product->picking_strategy;
        }

        return $payload;
    }

    /**
     * @return array{id: int, code: string, name: string}|null
     */
    protected function formatWarehouse(?Warehouse $warehouse): ?array
    {
        return $warehouse === null ? null : [
            'id' => $warehouse->id,
            'code' => $warehouse->code,
            'name' => $warehouse->name,
        ];
    }
}
