<?php

namespace App\Http\Resources\Hr;

use App\Models\Pph21TerBracket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Pph21TerBracket $resource
 */
class Pph21TerBracketResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'category' => $this->resource->category,
            'gross_from' => $this->resource->gross_from,
            'gross_to' => $this->resource->gross_to,
            'rate_percent' => $this->resource->rate_percent,
            'effective_from' => $this->resource->effective_from->toDateString(),
            'effective_to' => $this->resource->effective_to?->toDateString(),
            'is_active' => (bool) $this->resource->is_active,
        ];
    }
}
