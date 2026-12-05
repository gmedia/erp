<?php

namespace App\Http\Resources\Assistant;

use App\Services\Assistant\Knowledge\KnowledgeHit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin KnowledgeHit
 */
class AssistantGuideHitResource extends JsonResource
{
    /**
     * @return array{source: string, anchor: string|null, heading: string, snippet: string, url: string}
     */
    public function toArray(Request $request): array
    {
        /** @var KnowledgeHit $hit */
        $hit = $this->resource;

        return [
            'source' => $hit->slug,
            'anchor' => $hit->anchor,
            'heading' => $hit->heading,
            'snippet' => $hit->snippet,
            'url' => $hit->url,
        ];
    }
}
