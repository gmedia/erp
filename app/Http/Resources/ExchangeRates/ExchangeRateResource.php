<?php

namespace App\Http\Resources\ExchangeRates;

use App\Models\Branch;
use App\Models\ExchangeRate;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ExchangeRate
 */
class ExchangeRateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ExchangeRate $rate */
        $rate = $this->resource;

        return [
            'id' => $rate->id,
            'ulid' => $rate->ulid,
            'company_id' => $rate->company_id,
            'branch_id' => $rate->branch_id,
            'branch' => $this->whenLoaded('branch', fn () => $this->summarizeBranch($rate->branch)),
            'from_currency' => $rate->from_currency,
            'to_currency' => $rate->to_currency,
            'rate_type' => $rate->rate_type,
            'rate' => $rate->rate,
            'effective_from' => $rate->effective_from->format('Y-m-d'),
            'effective_to' => $rate->effective_to?->format('Y-m-d'),
            'source' => $rate->source,
            'notes' => $rate->notes,
            'created_by' => $rate->created_by,
            'creator' => $this->whenLoaded('creator', fn () => $this->summarizeCreator($rate->creator)),
            'created_at' => $rate->created_at,
            'updated_at' => $rate->updated_at,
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
