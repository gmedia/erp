<?php

namespace App\Http\Resources\Recruitment;

use App\Models\JobOffer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Penawaran kerja (T6D-PR1, #1391). `ulid` adalah kunci URL publik; `id` tetap untuk FK (Rule 10).
 *
 * @property JobOffer $resource
 *
 * @mixin JobOffer
 */
class JobOfferResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $offer = $this->resource;

        return [
            'id' => $offer->id,
            'ulid' => $offer->ulid,
            'company_id' => $offer->company_id,
            'job_applicant_id' => $offer->job_applicant_id,
            'position_id' => $offer->position_id,
            'salary' => $offer->salary,
            'status' => $offer->status,
            'offered_at' => $offer->offered_at?->toIso8601String(),
            'responded_at' => $offer->responded_at?->toIso8601String(),
            'notes' => $offer->notes,
            'created_at' => $offer->created_at?->toIso8601String(),
            'updated_at' => $offer->updated_at?->toIso8601String(),
        ];
    }
}
