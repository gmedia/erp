<?php

namespace App\Http\Resources\BlanketAgreements;

use App\Models\BlanketPurchaseAgreement;
use App\Models\BlanketPurchaseAgreementItem;
use App\Models\Branch;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property BlanketPurchaseAgreement $resource
 */
class BlanketPurchaseAgreementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $agreement = $this->resource;
        $supplier = $agreement->relationLoaded('supplier') ? $agreement->supplier : null;
        $branch = $agreement->relationLoaded('branch') ? $agreement->branch : null;
        $creator = $agreement->relationLoaded('creator') ? $agreement->creator : null;
        $updater = $agreement->relationLoaded('updater') ? $agreement->updater : null;
        $itemsLoaded = $agreement->relationLoaded('items');

        $totalContracted = '0.0000';
        $totalReleased = '0.0000';

        if ($itemsLoaded) {
            /** @var Collection<int, BlanketPurchaseAgreementItem> $items */
            $items = $agreement->items;

            foreach ($items as $item) {
                $totalContracted = bcadd($totalContracted, (string) $item->contracted_qty, 4);
                $totalReleased = bcadd($totalReleased, (string) $item->released_qty, 4);
            }
        }

        $remainingQty = bcsub($totalContracted, $totalReleased, 4);

        return [
            'id' => $agreement->id,
            'ulid' => $agreement->ulid,
            'company_id' => $agreement->company_id,
            'branch_id' => $agreement->branch_id,
            'branch' => $branch instanceof Branch ? [
                'id' => $branch->id,
                'name' => $branch->name,
            ] : null,
            'supplier_id' => $agreement->supplier_id,
            'supplier' => $supplier instanceof Supplier ? [
                'id' => $supplier->id,
                'ulid' => $supplier->ulid,
                'name' => $supplier->name,
                'email' => $supplier->email,
            ] : null,
            'number' => $agreement->number,
            'title' => $agreement->title,
            'currency_code' => $agreement->currency_code,
            'start_date' => $agreement->start_date->toDateString(),
            'end_date' => $agreement->end_date->toDateString(),
            'max_amount' => $agreement->max_amount !== null ? (string) $agreement->max_amount : null,
            'committed_amount' => (string) $agreement->committed_amount,
            'remaining_amount' => $agreement->remainingMaxAmount(),
            'status' => $agreement->status,
            'terms' => $agreement->terms,
            'notes' => $agreement->notes,
            'activated_at' => $agreement->activated_at?->toIso8601String(),
            'closed_at' => $agreement->closed_at?->toIso8601String(),
            'close_reason' => $agreement->close_reason,
            'created_by' => $agreement->created_by !== null ? [
                'id' => $agreement->created_by,
                'name' => $creator instanceof User ? $creator->name : null,
            ] : null,
            'updated_by' => $agreement->updated_by !== null ? [
                'id' => $agreement->updated_by,
                'name' => $updater instanceof User ? $updater->name : null,
            ] : null,
            'items_count' => $agreement->items_count ?? ($itemsLoaded ? $agreement->items->count() : null),
            'summary' => [
                'remaining_max_amount' => $agreement->remainingMaxAmount(),
                'total_contracted_qty' => $itemsLoaded ? $totalContracted : null,
                'total_released_qty' => $itemsLoaded ? $totalReleased : null,
                'remaining_qty' => $itemsLoaded ? (bccomp($remainingQty, '0', 4) < 0 ? '0.0000' : $remainingQty) : null,
            ],
            'items' => $this->whenLoaded(
                'items',
                fn () => BlanketPurchaseAgreementItemResource::collection($agreement->items),
            ),
            'created_at' => $agreement->created_at?->toIso8601String(),
            'updated_at' => $agreement->updated_at?->toIso8601String(),
        ];
    }
}
