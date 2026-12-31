<?php

namespace App\Http\Resources\PersonalDataRequests;

use App\Models\PersonalDataRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * @property PersonalDataRequest $resource
 */
class PersonalDataRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $item = $this->resource;

        return [
            'id' => $item->id,
            'ulid' => $item->ulid,
            'request_number' => $item->request_number,
            'type' => $item->type,
            'status' => $item->status,
            'subject' => [
                'type' => $item->subject_type,
                'ulid' => $item->subject_ulid,
                'name' => $item->subjectName,
            ],
            'requester_relation' => $item->requester_relation,
            'requester_name' => $item->requester_name,
            'requester_contact' => $item->requester_contact,
            'description' => $item->description,
            'received_at' => $item->received_at->toIso8601String(),
            'due_at' => $item->due_at->toIso8601String(),
            'deadline_state' => $item->deadlineState(),
            'notification_state' => $item->notificationState(),
            'verification_note' => $item->verification_note,
            'completion_note' => $item->completion_note,
            'rejection_reason' => $item->rejection_reason,
            'documents_archived' => $item->documents_archived,
            'has_pending_files' => $item->pending_files !== null,
            'result' => $item->result,
            'steps' => [
                'registered' => $this->stepData($item->created_at, $item->registrar),
                'verified' => $this->stepData($item->verified_at, $item->verifier),
                'approved' => $this->stepData($item->approved_at, $item->approver),
                'exported' => $this->stepData($item->exported_at, $item->exporter),
                'completed' => $this->stepData($item->completed_at, $item->completer),
                'rejected' => $this->stepData($item->rejected_at, $item->rejecter),
                'notified' => $this->stepData($item->notified_at, $item->notifier),
            ],
        ];
    }

    /**
     * @return array{at: string, by: array{id: int, name: string}|null}|null
     */
    private function stepData(?Carbon $at, ?User $user): ?array
    {
        return $at === null ? null : [
            'at' => $at->toIso8601String(),
            'by' => $user === null ? null : ['id' => $user->id, 'name' => $user->name],
        ];
    }
}
