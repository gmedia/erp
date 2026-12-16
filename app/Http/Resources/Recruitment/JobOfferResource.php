<?php

namespace App\Http\Resources\Recruitment;

use App\Models\JobApplicant;
use App\Models\JobOffer;
use App\Models\JobVacancy;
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
        $applicant = $offer->relationLoaded('applicant') ? $offer->getRelation('applicant') : null;
        $applicant = $applicant instanceof JobApplicant ? $applicant : null;
        $vacancy = $applicant?->relationLoaded('vacancy') ? $applicant->getRelation('vacancy') : null;
        $vacancy = $vacancy instanceof JobVacancy ? $vacancy : null;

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
            'applicant' => $this->whenLoaded('applicant', fn (): ?array => $applicant === null ? null : [
                'id' => $applicant->id,
                'ulid' => $applicant->ulid,
                'name' => $applicant->name,
                'email' => $applicant->email,
                'vacancy' => $vacancy === null ? null : [
                    'id' => $vacancy->id,
                    'ulid' => $vacancy->ulid,
                    'code' => $vacancy->code,
                    'title' => $vacancy->title,
                ],
            ]),
            'created_at' => $offer->created_at?->toIso8601String(),
            'updated_at' => $offer->updated_at?->toIso8601String(),
        ];
    }
}
