<?php

namespace App\Http\Resources\Crm;

use App\Models\CrmActivity;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\FieldSalesVisit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Aktivitas CRM (T2C-PR2, #999). `ulid` = kunci URL publik; `id` untuk FK (Rule 10).
 * Pemanggil WAJIB eager-load {@see CrmActivity::RESOURCE_RELATIONS}.
 *
 * Subjek dikirim sebagai referensi ringan (tipe + id + ulid) dari kolom morph. Relasi `subject`
 * sudah di-eager-load hanya dengan kolom `id,ulid` (lihat {@see CrmActivity::RESOURCE_RELATIONS}),
 * sehingga tidak ada N+1 dan model subjek tidak dimuat penuh.
 *
 * @property CrmActivity $resource
 *
 * @mixin CrmActivity
 */
class CrmActivityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $activity = $this->resource;

        return [
            'id' => $activity->id,
            'ulid' => $activity->ulid,
            'activity_type' => $activity->activity_type,
            'title' => $activity->title,
            'description' => $activity->description,
            'status' => $activity->status,
            'scheduled_at' => $activity->scheduled_at?->toIso8601String(),
            'completed_at' => $activity->completed_at?->toIso8601String(),
            'subject' => [
                'type' => $this->subjectKind($activity->subject_type),
                'id' => $activity->subject_id,
                'ulid' => $this->subjectUlid($activity),
            ],
            'branch' => $activity->branch->only(['id', 'name']),
            'company' => $activity->company?->only(['id', 'name']),
            'assignee' => $activity->assignee?->only(['id', 'name']),
            'creator' => $activity->creator?->only(['id', 'name']),
            'created_at' => $activity->created_at?->toIso8601String(),
            'updated_at' => $activity->updated_at?->toIso8601String(),
        ];
    }

    private function subjectUlid(CrmActivity $activity): ?string
    {
        $subject = $activity->subject;

        return $subject instanceof CrmLead || $subject instanceof CrmOpportunity || $subject instanceof FieldSalesVisit
            ? $subject->ulid
            : null;
    }

    private function subjectKind(string $subjectType): string
    {
        return match ($subjectType) {
            CrmLead::class => 'lead',
            CrmOpportunity::class => 'opportunity',
            FieldSalesVisit::class => 'field_sales_visit',
            default => $subjectType,
        };
    }
}
