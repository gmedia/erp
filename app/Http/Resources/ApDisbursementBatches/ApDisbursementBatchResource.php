<?php

namespace App\Http\Resources\ApDisbursementBatches;

use App\Models\ApDisbursementBatch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property ApDisbursementBatch $resource */
class ApDisbursementBatchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isExported = $this->resource->status === ApDisbursementBatch::STATUS_EXPORTED;

        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'batch_number' => $this->resource->batch_number,
            'export_driver' => $this->resource->export_driver,
            'currency' => $this->resource->currency,
            'payments_count' => $this->resource->payments_count,
            'total_amount' => (string) $this->resource->total_amount,
            'status' => $this->resource->status,
            'file_sha256' => $this->resource->file_sha256,
            'prepared_by_user_id' => $this->resource->prepared_by_user_id,
            'approved_by_user_id' => $this->resource->approved_by_user_id,
            'approved_at' => $this->resource->approved_at?->toIso8601String(),
            'exported_at' => $this->resource->exported_at?->toIso8601String(),
            'download_url' => $this->when(
                $isExported,
                fn () => url('/api/ap-disbursement-batches/' . $this->resource->ulid . '/download'),
            ),
            'source_bank_account' => $this->whenLoaded(
                'sourceBankAccount',
                fn () => [
                    'id' => $this->resource->sourceBankAccount->id,
                    'code' => $this->resource->sourceBankAccount->code,
                    'name' => $this->resource->sourceBankAccount->name,
                ],
            ),
            'items' => $this->whenLoaded(
                'items',
                fn () => $this->resource->items->map(fn ($item) => [
                    'id' => $item->id,
                    'ap_payment_id' => $item->ap_payment_id,
                    'beneficiary_name' => $item->beneficiary_name,
                    'beneficiary_bank_code' => $item->beneficiary_bank_code,
                    'beneficiary_account_number' => $item->beneficiary_account_number,
                    'amount' => (string) $item->amount,
                    'reference_note' => $item->reference_note,
                ])->values()->all(),
            ),
            'created_at' => $this->resource->created_at?->toIso8601String(),
            'updated_at' => $this->resource->updated_at?->toIso8601String(),
        ];
    }
}
