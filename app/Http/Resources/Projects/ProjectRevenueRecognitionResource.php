<?php

namespace App\Http\Resources\Projects;

use App\Models\ProjectRevenueRecognition;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pengakuan pendapatan proyek (T4C-PR3b, #1113).
 *
 * @property ProjectRevenueRecognition $resource
 *
 * @mixin ProjectRevenueRecognition
 */
class ProjectRevenueRecognitionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $recognition = $this->resource;

        return [
            'id' => $recognition->id,
            'ulid' => $recognition->ulid,
            'company_id' => $recognition->company_id,
            'branch_id' => $recognition->branch_id,
            'project_id' => $recognition->project_id,
            'project' => $recognition->relationLoaded('project') && $recognition->project !== null
                ? ['id' => $recognition->project->id, 'ulid' => $recognition->project->ulid, 'project_number' => $recognition->project->project_number, 'name' => $recognition->project->name]
                : null,
            'period_year' => $recognition->period_year,
            'period_month' => $recognition->period_month,
            'recognition_date' => $recognition->recognition_date->toDateString(),
            'estimated_total_cost' => $recognition->estimated_total_cost,
            'actual_cost_to_date' => $recognition->actual_cost_to_date,
            'completion_percentage' => $recognition->completion_percentage,
            'cumulative_recognized_revenue' => $recognition->cumulative_recognized_revenue,
            'period_recognized_revenue' => $recognition->period_recognized_revenue,
            'unbilled_revenue_delta' => $recognition->unbilled_revenue_delta,
            'deferred_revenue_delta' => $recognition->deferred_revenue_delta,
            'journal_entry_id' => $recognition->journal_entry_id,
            'journal_entry' => $recognition->relationLoaded('journalEntry') && $recognition->journalEntry !== null
                ? ['id' => $recognition->journalEntry->id, 'entry_number' => $recognition->journalEntry->entry_number]
                : null,
            'status' => $recognition->status,
            'notes' => $recognition->notes,
            'created_at' => $recognition->created_at?->toIso8601String(),
            'updated_at' => $recognition->updated_at?->toIso8601String(),
        ];
    }
}
