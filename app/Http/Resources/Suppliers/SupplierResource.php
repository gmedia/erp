<?php

namespace App\Http\Resources\Suppliers;

use App\Http\Resources\Concerns\BuildsPartyResourceData;
use App\Http\Resources\Concerns\ExposesCustomFields;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Supplier $resource
 */
/**
 * @mixin Supplier
 */
class SupplierResource extends JsonResource
{
    use BuildsPartyResourceData;
    use ExposesCustomFields;

    /**
     * Transform the resource into an array.
     *
     * @param  Request  $request
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        $data = $this->partyResourceData();
        $customFields = $this->customFieldsPayload($request);

        if ($customFields !== null) {
            $data['custom_fields'] = $customFields;
        }

        return $data;
    }

    protected function customFieldEntity(): string
    {
        return 'suppliers';
    }
}
