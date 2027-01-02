<?php

namespace App\Http\Resources\Reports;

use App\Models\DemandForecastReplenishmentRun;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRfq;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property DemandForecastReplenishmentRun $resource
 */
class DemandForecastReplenishmentRunResource extends JsonResource
{
    public function __construct($resource, private readonly bool $idempotentReplay = false)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $run = $this->resource;
        $branch = $run->branch;
        $document = $run->target_type === DemandForecastReplenishmentRun::TARGET_PURCHASE_REQUEST
            ? $run->purchaseRequest
            : $run->purchaseRfq;

        $documentPayload = null;

        if ($document instanceof PurchaseRequest) {
            $documentPayload = [
                'type' => DemandForecastReplenishmentRun::TARGET_PURCHASE_REQUEST,
                'id' => $document->id,
                'ulid' => $document->ulid,
                'number' => $document->pr_number,
                'status' => $document->status,
            ];
        } elseif ($document instanceof PurchaseRfq) {
            $documentPayload = [
                'type' => DemandForecastReplenishmentRun::TARGET_PURCHASE_RFQ,
                'id' => $document->id,
                'ulid' => $document->ulid,
                'number' => $document->number,
                'status' => $document->status,
            ];
        }

        return [
            'id' => $run->id,
            'ulid' => $run->ulid,
            'company_id' => $run->company_id,
            'branch_id' => $run->branch_id,
            'branch' => [
                'id' => $branch->id,
                'ulid' => $branch->ulid,
                'name' => $branch->name,
            ],
            'target_type' => $run->target_type,
            'purchase_request_id' => $run->purchase_request_id,
            'purchase_rfq_id' => $run->purchase_rfq_id,
            'idempotency_key' => $run->idempotency_key,
            'idempotent_replay' => $this->idempotentReplay,
            'item_count' => $run->item_count,
            'total_requested_qty' => (string) $run->total_requested_qty,
            'forecast_params' => $run->forecast_params_json ?? [],
            'created_by' => $run->created_by,
            'executed_at' => $run->executed_at->toIso8601String(),
            'document' => $documentPayload,
            'created_at' => $run->created_at?->toIso8601String(),
        ];
    }
}
