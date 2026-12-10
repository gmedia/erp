<?php

namespace App\Http\Resources\Branches;

use App\Http\Resources\SimpleCrudResource;
use Illuminate\Http\Request;

class BranchResource extends SimpleCrudResource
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
            'company_id' => $this->resource->company_id,
            'npwp_16' => $this->resource->npwp_16,
            'nitku_22' => $this->resource->nitku_22,
            'is_pkp' => (bool) $this->resource->is_pkp,
            'tax_office_code' => $this->resource->tax_office_code,
            'tax_address' => $this->resource->tax_address,
        ]);
    }
}
