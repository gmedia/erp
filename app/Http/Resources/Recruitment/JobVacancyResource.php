<?php

namespace App\Http\Resources\Recruitment;

use App\Models\JobVacancy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lowongan kerja (T6D-PR1, #1391). `ulid` adalah kunci URL publik; `id` tetap untuk FK (Rule 10).
 *
 * @property JobVacancy $resource
 *
 * @mixin JobVacancy
 */
class JobVacancyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $vacancy = $this->resource;

        return [
            'id' => $vacancy->id,
            'ulid' => $vacancy->ulid,
            'company_id' => $vacancy->company_id,
            'branch_id' => $vacancy->branch_id,
            'department_id' => $vacancy->department_id,
            'position_id' => $vacancy->position_id,
            'code' => $vacancy->code,
            'title' => $vacancy->title,
            'description' => $vacancy->description,
            'employment_type' => $vacancy->employment_type,
            'headcount' => $vacancy->headcount,
            'status' => $vacancy->status,
            'applicants_count' => $vacancy->applicants_count ?? null,
            'opened_at' => $vacancy->opened_at?->toIso8601String(),
            'closed_at' => $vacancy->closed_at?->toIso8601String(),
            'created_at' => $vacancy->created_at?->toIso8601String(),
            'updated_at' => $vacancy->updated_at?->toIso8601String(),
        ];
    }
}
