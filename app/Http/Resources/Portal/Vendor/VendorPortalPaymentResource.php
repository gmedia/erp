<?php

namespace App\Http\Resources\Portal\Vendor;

use App\Models\ApPayment;
use App\Models\ApPaymentAllocation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ApPayment $resource
 */
class VendorPortalPaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $allocations = [];

        if ($this->resource->relationLoaded('allocations')) {
            $allocations = $this->resource->allocations
                ->map(static fn (ApPaymentAllocation $allocation): array => [
                    'bill_ulid' => $allocation->supplierBill->ulid,
                    'bill_number' => $allocation->supplierBill->bill_number,
                    'allocated_amount' => (string) $allocation->allocated_amount,
                    // Potongan & PPh yang dipotong saat pembayaran: vendor perlu melihat keduanya
                    // agar selisih pelunasan tagihan dapat direkonsiliasi.
                    'discount_taken' => (string) $allocation->discount_taken,
                    'withholding_amount' => (string) $allocation->withholding_amount,
                ])
                ->values()
                ->all();
        }

        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'payment_number' => $this->resource->payment_number,
            'payment_date' => $this->resource->payment_date->toDateString(),
            'payment_method' => $this->resource->payment_method,
            'currency' => $this->resource->currency,
            'total_amount' => (string) $this->resource->total_amount,
            'total_allocated' => (string) $this->resource->total_allocated,
            'total_unallocated' => (string) $this->resource->total_unallocated,
            'reference' => $this->resource->reference,
            'status' => $this->resource->status,
            'notes' => $this->resource->notes,
            'allocations' => $allocations,
        ];
    }
}
