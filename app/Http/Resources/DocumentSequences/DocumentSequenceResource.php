<?php

namespace App\Http\Resources\DocumentSequences;

use App\Models\DocumentSequence;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property DocumentSequence $resource
 */
/**
 * @mixin DocumentSequence
 */
class DocumentSequenceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'company_id' => $this->resource->company_id,
            'branch_id' => $this->resource->branch_id,
            'branch' => $this->whenLoaded('branch', fn () => $this->resource->branch?->only(['id', 'name'])),
            'document_type' => $this->resource->document_type,
            'prefix' => $this->resource->prefix,
            'format_pattern' => $this->resource->format_pattern,
            'period_key' => $this->resource->period_key,
            'reset_policy' => $this->resource->reset_policy,
            'padding' => $this->resource->padding,
            'last_number' => $this->resource->last_number,
            'is_active' => $this->resource->is_active,
            'created_at' => $this->resource->created_at?->toIso8601String(),
            'updated_at' => $this->resource->updated_at?->toIso8601String(),
        ];
    }
}
