<?php

namespace App\Http\Resources\Hr;

use App\Models\Pph21ProgressiveBracket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Pph21ProgressiveBracket $resource
 */
class Pph21ProgressiveBracketResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'taxable_from' => $this->resource->taxable_from,
            'taxable_to' => $this->resource->taxable_to,
            'rate_percent' => $this->resource->rate_percent,
            'effective_from' => $this->resource->effective_from->toDateString(),
            'effective_to' => $this->resource->effective_to?->toDateString(),
            'is_active' => (bool) $this->resource->is_active,
        ];
    }
}
