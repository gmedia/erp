<?php

namespace App\Http\Resources\Crm;

use App\Models\CrmOpportunity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Peluang CRM (T2C-PR3, #1009). `ulid` adalah kunci URL publik; `id` tetap untuk FK (Rule 10).
 * Pemanggil WAJIB eager-load {@see CrmOpportunity::RESOURCE_RELATIONS} dan `activities_count` (nol N+1).
 *
 * @property CrmOpportunity $resource
 *
 * @mixin CrmOpportunity
 */
class CrmOpportunityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $opportunity = $this->resource;

        return [
            'id' => $opportunity->id,
            'ulid' => $opportunity->ulid,
            'opportunity_number' => $opportunity->opportunity_number,
            'branch_id' => $opportunity->branch_id,
            'branch' => $opportunity->branch->only(['id', 'name']),
            'company_id' => $opportunity->company_id,
            'crm_lead_id' => $opportunity->crm_lead_id,
            'lead' => $opportunity->lead?->only(['id', 'ulid', 'lead_number', 'company_name']),
            'customer_id' => $opportunity->customer_id,
            'customer' => $opportunity->customer?->only(['id', 'name']),
            'owner_id' => $opportunity->owner_id,
            'owner' => $opportunity->owner?->only(['id', 'name']),
            'title' => $opportunity->title,
            'stage' => $opportunity->stage,
            'probability' => $opportunity->probability,
            'expected_amount' => $opportunity->expected_amount,
            'currency' => $opportunity->currency,
            'expected_close_date' => $opportunity->expected_close_date?->format('Y-m-d'),
            'closed_at' => $opportunity->closed_at?->toIso8601String(),
            'lost_reason' => $opportunity->lost_reason,
            'status' => $opportunity->status,
            'sales_quotation_id' => $opportunity->sales_quotation_id,
            'sales_quotation' => $opportunity->salesQuotation?->only(['id', 'ulid', 'quotation_number', 'status']),
            'notes' => $opportunity->notes,
            'activities_count' => (int) ($opportunity->activities_count ?? 0),
            'available_stages' => $this->availableStages($opportunity),
            'created_by' => $opportunity->created_by,
            'creator' => $opportunity->creator?->only(['id', 'name']),
            'created_at' => $opportunity->created_at?->toIso8601String(),
            'updated_at' => $opportunity->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Tahap berikutnya yang sah dari tahap saat ini (kosong untuk tahap final / tertutup).
     *
     * @return list<string>
     */
    private function availableStages(CrmOpportunity $opportunity): array
    {
        if ($opportunity->status !== CrmOpportunity::STATUS_OPEN) {
            return [];
        }

        return CrmOpportunity::TRANSITIONS[$opportunity->stage] ?? [];
    }
}
