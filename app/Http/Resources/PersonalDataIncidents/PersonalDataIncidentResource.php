<?php

namespace App\Http\Resources\PersonalDataIncidents;

use App\Models\PersonalDataIncident;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property PersonalDataIncident $resource
 */
class PersonalDataIncidentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $item = $this->resource;
        $deadlineState = $item->deadlineState();

        return [
            'id' => $item->id,
            'ulid' => $item->ulid,
            'company_id' => $item->company_id,
            'branch_id' => $item->branch_id,
            'branch' => $item->branch === null ? null : [
                'id' => $item->branch->id,
                'name' => $item->branch->name,
            ],
            'incident_number' => $item->incident_number,
            'title' => $item->title,
            'severity' => $item->severity,
            'status' => $item->status,
            'close_pending' => $item->isClosePending(),
            'detected_at' => $item->detected_at->toIso8601String(),
            'deadline_at' => $item->deadline_at->toIso8601String(),
            'deadline_state' => $deadlineState,
            'remaining_seconds' => $item->remainingSeconds(),
            'remaining_hours' => $item->remainingHours(),
            'is_approaching' => $deadlineState === 'approaching',
            'is_overdue' => $deadlineState === 'overdue',
            'affected_data_categories' => $item->affected_data_categories,
            'estimated_affected_count' => $item->estimated_affected_count,
            'summary' => $item->summary,
            'containment_actions' => $item->containment_actions,
            'authority_notified_at' => $item->authority_notified_at?->toIso8601String(),
            'subjects_notified_at' => $item->subjects_notified_at?->toIso8601String(),
            'notification_reference' => $item->notification_reference,
            'reported_by' => $this->userRef($item->reporter),
            'closed_by' => $this->userRef($item->closer),
            'close_approved_by' => $this->userRef($item->closeApprover),
            'closed_at' => $item->closed_at?->toIso8601String(),
            'closure_notes' => $item->closure_notes,
            'created_at' => $item->created_at?->toIso8601String(),
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{id: int, name: string}|null
     */
    private function userRef(?User $user): ?array
    {
        return $user === null ? null : [
            'id' => $user->id,
            'name' => $user->name,
        ];
    }
}
