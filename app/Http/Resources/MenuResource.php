<?php

namespace App\Http\Resources;

use App\Models\Menu;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Menu
 */
class MenuResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'name' => $this->name,
            'display_name' => $this->display_name,
            'icon' => $this->icon,
            'url' => $this->url ? "/{$this->url}" : null,
            'children' => $this->relationLoaded('children')
                ? $this->children
                    ->map(fn (Menu $child): array => (new self($child))->toArray($request))
                    ->values()
                    ->all()
                : [],
        ];
    }
}
