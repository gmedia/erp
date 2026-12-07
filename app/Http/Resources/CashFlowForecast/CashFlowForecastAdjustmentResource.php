<?php

namespace App\Http\Resources\CashFlowForecast;

use App\Models\Branch;
use App\Models\CashFlowForecastAdjustment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CashFlowForecastAdjustment
 */
class CashFlowForecastAdjustmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var CashFlowForecastAdjustment $adjustment */
        $adjustment = $this->resource;

        return [
            'id' => $adjustment->id,
            'ulid' => $adjustment->ulid,
            'company_id' => $adjustment->company_id,
            'branch_id' => $adjustment->branch_id,
            'branch' => $this->whenLoaded('branch', fn () => $this->summarizeBranch($adjustment->branch)),
            'scenario' => $adjustment->scenario,
            'direction' => $adjustment->direction,
            'category' => $adjustment->category,
            'expected_date' => $adjustment->expected_date->format('Y-m-d'),
            'currency' => $adjustment->currency,
            'amount' => $adjustment->amount,
            'description' => $adjustment->description,
            'is_active' => $adjustment->is_active,
            'created_by' => $adjustment->created_by,
            'creator' => $this->whenLoaded('creator', fn () => $this->summarizeCreator($adjustment->creator)),
            'created_at' => $adjustment->created_at,
            'updated_at' => $adjustment->updated_at,
        ];
    }

    /**
     * @return array{id: int, name: string}|null
     */
    private function summarizeBranch(mixed $branch): ?array
    {
        return $branch instanceof Branch ? ['id' => $branch->id, 'name' => $branch->name] : null;
    }

    /**
     * @return array{id: int, name: string}|null
     */
    private function summarizeCreator(mixed $creator): ?array
    {
        return $creator instanceof User ? ['id' => $creator->id, 'name' => $creator->name] : null;
    }
}
