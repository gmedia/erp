<?php

namespace App\Http\Resources\Uploads;

use App\Models\ChunkedUpload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ChunkedUpload
 */
class ChunkedUploadResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'upload_id' => $this->id,
            'purpose' => $this->purpose,
            'file_name' => $this->original_name,
            'file_size' => $this->total_size,
            'total_chunks' => $this->total_chunks,
            'received_chunks' => $this->received_chunks,
            'received_indexes' => $this->whenLoaded(
                'chunks',
                fn () => $this->chunks->pluck('chunk_index')->sort()->values()->all(),
                fn () => [],
            ),
            'status' => $this->status,
            'mime_type' => $this->mime_type,
            'expires_at' => $this->expires_at->toIso8601String(),
        ];
    }
}
