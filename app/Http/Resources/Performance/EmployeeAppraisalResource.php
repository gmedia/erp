<?php

namespace App\Http\Resources\Performance;

use App\Models\EmployeeAppraisal;
use App\Support\Performance\AppraisalVisibility;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Penilaian kinerja karyawan (T6D-PR3, #1393). `ulid` adalah kunci URL publik; `id` tetap untuk FK (Rule 10).
 *
 * UU PDP / minimisasi data: skor dan total hanya dikirim bila pemirsa berhak melihat penilaian
 * (karyawan terkait, reviewer, atau HR ber-izin). Pemirsa lain menerima metadata tanpa nilai.
 *
 * @property EmployeeAppraisal $resource
 *
 * @mixin EmployeeAppraisal
 */
class EmployeeAppraisalResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $appraisal = $this->resource;
        $canViewScores = AppraisalVisibility::canView($appraisal, $request->user());

        return [
            'id' => $appraisal->id,
            'ulid' => $appraisal->ulid,
            'company_id' => $appraisal->company_id,
            'branch_id' => $appraisal->branch_id,
            'appraisal_cycle_id' => $appraisal->appraisal_cycle_id,
            'employee_id' => $appraisal->employee_id,
            'reviewer_user_id' => $appraisal->reviewer_user_id,
            'status' => $appraisal->status,
            'employee' => $canViewScores && $appraisal->relationLoaded('employee') && $appraisal->employee !== null
                ? ['id' => $appraisal->employee->id, 'name' => $appraisal->employee->name]
                : null,
            'cycle' => $appraisal->relationLoaded('cycle') && $appraisal->cycle !== null
                ? [
                    'id' => $appraisal->cycle->id,
                    'ulid' => $appraisal->cycle->ulid,
                    'name' => $appraisal->cycle->name,
                    'status' => $appraisal->cycle->status,
                ]
                : null,
            'total_score' => $canViewScores ? $appraisal->total_score : null,
            'notes' => $canViewScores ? $appraisal->notes : null,
            'scores' => $canViewScores
                ? $appraisal->scores->map(fn ($score) => [
                    'kpi_indicator_id' => $score->kpi_indicator_id,
                    'score' => $score->score,
                    'weighted_score' => $score->weighted_score,
                ])->values()->all()
                : [],
            'submitted_at' => $appraisal->submitted_at?->toIso8601String(),
            'calibrated_at' => $appraisal->calibrated_at?->toIso8601String(),
            'finalized_at' => $appraisal->finalized_at?->toIso8601String(),
            'created_at' => $appraisal->created_at?->toIso8601String(),
            'updated_at' => $appraisal->updated_at?->toIso8601String(),
        ];
    }
}
