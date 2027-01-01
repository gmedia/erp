<?php

namespace App\Http\Resources\BlanketAgreements;

use App\Models\BlanketPurchaseAgreementRelease;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property BlanketPurchaseAgreementRelease $resource
 */
class BlanketPurchaseAgreementReleaseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $release = $this->resource;
        $purchaseOrder = $release->relationLoaded('purchaseOrder') ? $release->purchaseOrder : null;
        $releaser = $release->relationLoaded('releaser') ? $release->releaser : null;

        return [
            'id' => $release->id,
            'company_id' => $release->company_id,
            'blanket_purchase_agreement_id' => $release->blanket_purchase_agreement_id,
            'purchase_order_id' => $release->purchase_order_id,
            'purchase_order_ulid' => $purchaseOrder instanceof PurchaseOrder ? $purchaseOrder->ulid : null,
            'po_number' => $purchaseOrder instanceof PurchaseOrder ? $purchaseOrder->po_number : null,
            'purchase_order' => $purchaseOrder instanceof PurchaseOrder ? [
                'id' => $purchaseOrder->id,
                'ulid' => $purchaseOrder->ulid,
                'po_number' => $purchaseOrder->po_number,
                'status' => $purchaseOrder->status,
                'grand_total' => (string) $purchaseOrder->grand_total,
            ] : null,
            'released_amount' => (string) $release->released_amount,
            'released_at' => $release->released_at->toIso8601String(),
            'release_date' => $release->released_at->toDateString(),
            'released_by' => $release->released_by !== null ? [
                'id' => $release->released_by,
                'name' => $releaser instanceof User ? $releaser->name : null,
            ] : null,
            'notes' => $release->notes,
            'created_at' => $release->created_at?->toIso8601String(),
            'updated_at' => $release->updated_at?->toIso8601String(),
        ];
    }
}
