<?php

namespace App\Http\Resources\Customers;

use App\Http\Resources\Concerns\BuildsPartyResourceData;
use App\Http\Resources\Concerns\ExposesCustomFields;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Customer $resource
 */
/**
 * @mixin Customer
 */
class CustomerResource extends JsonResource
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
        $data = $this->partyResourceData(includeNotes: true);
        $data['credit_limit'] = $this->resource->credit_limit;
        // Baris baru yang belum dimuat ulang belum membawa nilai bawaan database.
        $data['payment_reminders_enabled'] = $this->resource->payment_reminders_enabled ?? true;
        $customFields = $this->customFieldsPayload($request);

        if ($customFields !== null) {
            $data['custom_fields'] = $customFields;
        }

        return $data;
    }

    protected function customFieldEntity(): string
    {
        return 'customers';
    }
}
