<?php

namespace App\Http\Resources\CustomerCategories;

use App\Http\Resources\SimpleCrudResource;
use Illuminate\Http\Request;

class CustomerCategoryResource extends SimpleCrudResource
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
