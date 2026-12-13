<?php

namespace App\Http\Resources\Recruitment;

use App\Models\JobApplicant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pelamar (T6D-PR1, #1391). Path berkas CV tidak diekspos; klien hanya melihat `has_resume`.
 *
 * @property JobApplicant $resource
 *
 * @mixin JobApplicant
 */
class JobApplicantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $applicant = $this->resource;

        return [
            'id' => $applicant->id,
            'ulid' => $applicant->ulid,
            'company_id' => $applicant->company_id,
            'branch_id' => $applicant->branch_id,
            'job_vacancy_id' => $applicant->job_vacancy_id,
            'name' => $applicant->name,
            'email' => $applicant->email,
            'phone' => $applicant->phone,
            'has_resume' => $applicant->resume_path !== null,
            'source' => $applicant->source,
            'stage' => $applicant->stage,
            'applied_at' => $applicant->applied_at?->toIso8601String(),
            'notes' => $applicant->notes,
            'converted_employee_id' => $applicant->converted_employee_id,
            'created_at' => $applicant->created_at?->toIso8601String(),
            'updated_at' => $applicant->updated_at?->toIso8601String(),
        ];
    }
}
