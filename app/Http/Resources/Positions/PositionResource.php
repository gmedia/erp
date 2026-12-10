<?php

namespace App\Http\Resources\Positions;

use App\Http\Resources\SimpleCrudResource;
use Illuminate\Http\Request;

class PositionResource extends SimpleCrudResource
{
    /**
     * @param  Request  $request
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        return [
            ...parent::toArray($request),
            'ulid' => $this->resource->ulid,
        ];
    }
}
