<?php

namespace App\Http\Resources\Units;

use App\Http\Resources\SimpleCrudResource;
use Illuminate\Http\Request;

class UnitResource extends SimpleCrudResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  Request  $request
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        return array_merge(parent::toArray($request), [
            'ulid' => $this->resource->ulid,
            'symbol' => $this->resource->symbol,
        ], $this->resource->getAttribute('conversion_factor') === null ? [] : [
            'conversion_factor' => (string) $this->resource->getAttribute('conversion_factor'),
        ]);
    }
}
