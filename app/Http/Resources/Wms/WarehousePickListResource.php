<?php

namespace App\Http\Resources\Wms;

use App\Models\WarehousePickTask;
use App\Models\WarehousePickWave;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Dokumen pick-list terstruktur untuk dicetak (T5C1-PR5, #1318).
 *
 * Berisi header wave, tugas terurut `pick_sequence`, rincian alokasi sortasi per pesanan
 * (mode batch), serta total kuantitas yang dihitung dengan BCMath.
 *
 * @property WarehousePickWave $resource
 */
class WarehousePickListResource extends JsonResource
{
    private const SCALE = 4;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $tasks = $this->resource->tasks;
        $requested = '0.0000';
        $picked = '0.0000';
        $allocationCount = 0;

        foreach ($tasks as $task) {
            $requested = bcadd($requested, (string) $task->requested_qty, self::SCALE);
            $picked = bcadd($picked, (string) $task->picked_qty, self::SCALE);
            $allocationCount += $task->allocations->count();
        }

        return [
            'wave' => [
                'id' => $this->resource->id,
                'ulid' => $this->resource->ulid,
                'wave_number' => $this->resource->wave_number,
                'status' => $this->resource->status,
                'picking_mode' => $this->resource->picking_mode,
                'released_at' => $this->resource->released_at,
                'warehouse' => $this->whenLoaded('warehouse', fn (): array => [
                    'id' => $this->resource->warehouse->id,
                    'ulid' => $this->resource->warehouse->ulid,
                    'code' => $this->resource->warehouse->code,
                    'name' => $this->resource->warehouse->name,
                ]),
                'staging_bin' => $this->whenLoaded('stagingBin', fn (): ?array => $this->resource->stagingBin === null ? null : [
                    'id' => $this->resource->stagingBin->id,
                    'ulid' => $this->resource->stagingBin->ulid,
                    'code' => $this->resource->stagingBin->code,
                ]),
            ],
            'generated_at' => now()->toIso8601String(),
            'tasks' => $tasks->map(fn (WarehousePickTask $task): array => $this->taskRow($task))->values()->all(),
            'totals' => [
                'tasks' => $tasks->count(),
                'allocations' => $allocationCount,
                'requested_qty' => $requested,
                'picked_qty' => $picked,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function taskRow(WarehousePickTask $task): array
    {
        return [
            'id' => $task->id,
            'ulid' => $task->ulid,
            'pick_sequence' => $task->pick_sequence,
            'status' => $task->status,
            'requested_qty' => $task->requested_qty,
            'picked_qty' => $task->picked_qty,
            'source_bin' => $task->relationLoaded('sourceBin') ? [
                'id' => $task->sourceBin->id,
                'ulid' => $task->sourceBin->ulid,
                'code' => $task->sourceBin->code,
                'barcode' => $task->sourceBin->barcode,
                'zone' => $task->sourceBin->relationLoaded('zone') ? $task->sourceBin->zone->code : null,
                'rack' => $task->sourceBin->relationLoaded('rack') && $task->sourceBin->rack !== null
                    ? $task->sourceBin->rack->code
                    : null,
            ] : null,
            'product' => $task->relationLoaded('product') ? [
                'id' => $task->product->id,
                'code' => $task->product->code,
                'name' => $task->product->name,
            ] : null,
            'lot' => $task->relationLoaded('lot') && $task->lot !== null ? [
                'id' => $task->lot->id,
                'lot_number' => $task->lot->lot_number,
                'expiry_date' => $task->lot->expiry_date,
            ] : null,
            'allocations' => $task->relationLoaded('allocations')
                ? WarehousePickTaskAllocationResource::collection($task->allocations)->resolve()
                : [],
        ];
    }
}
