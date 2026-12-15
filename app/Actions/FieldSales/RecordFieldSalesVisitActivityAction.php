<?php

namespace App\Actions\FieldSales;

use App\Models\CrmActivity;
use App\Models\FieldSalesVisit;
use Illuminate\Support\Carbon;

/**
 * Mencatat jejak aktivitas CRM untuk perubahan status Field Sales Visit (T6C-FS-PR2, #1457).
 *
 * Subjek morph adalah `FieldSalesVisit` itu sendiri; cabang/perusahaan diwarisi dari kunjungan
 * sehingga tidak pernah bisa dipalsukan lewat payload.
 */
class RecordFieldSalesVisitActivityAction
{
    public function execute(
        FieldSalesVisit $visit,
        string $title,
        ?string $description,
        string $status,
        ?int $actorId = null,
        ?Carbon $completedAt = null,
    ): CrmActivity {
        return CrmActivity::query()->create([
            'branch_id' => $visit->branch_id,
            'company_id' => $visit->company_id,
            'subject_type' => FieldSalesVisit::class,
            'subject_id' => $visit->id,
            'activity_type' => CrmActivity::TYPE_MEETING,
            'title' => $title,
            'description' => $description,
            'scheduled_at' => $visit->check_in_at,
            'completed_at' => $completedAt ?? Carbon::now(),
            'status' => $status,
            'assigned_to' => $visit->sales_user_id,
            'created_by' => $actorId ?? $visit->sales_user_id,
        ]);
    }
}
