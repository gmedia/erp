<?php

namespace App\Http\Resources\Crm;

use App\Models\CrmLead;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Prospek CRM (T2C-PR2, #999). `ulid` adalah kunci URL publik; `id` tetap untuk FK (Rule 10).
 * Pemanggil WAJIB eager-load {@see CrmLead::RESOURCE_RELATIONS} (nol N+1).
 *
 * @property CrmLead $resource
 *
 * @mixin CrmLead
 */
class CrmLeadResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $lead = $this->resource;

        return [
            'id' => $lead->id,
            'ulid' => $lead->ulid,
            'lead_number' => $lead->lead_number,
            'source' => $lead->source,
            'company_name' => $lead->company_name,
            'contact_name' => $lead->contact_name,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'address' => $lead->address,
            'estimated_value' => $lead->estimated_value,
            'currency' => $lead->currency,
            'status' => $lead->status,
            'notes' => $lead->notes,
            'converted_at' => $lead->converted_at?->toIso8601String(),
            'branch' => $lead->branch->only(['id', 'name']),
            'company' => $lead->company?->only(['id', 'name']),
            'owner' => $lead->owner?->only(['id', 'name']),
            'creator' => $lead->creator?->only(['id', 'name']),
            'converted_customer' => $lead->convertedCustomer?->only(['id', 'name']),
            'converted_opportunity' => $lead->convertedOpportunity?->only(['id', 'ulid', 'opportunity_number']),
            'created_at' => $lead->created_at?->toIso8601String(),
            'updated_at' => $lead->updated_at?->toIso8601String(),
        ];
    }
}
