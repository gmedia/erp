<?php

namespace App\Actions\Projects;

use App\Actions\Approvals\TriggerApprovalAction;
use App\Exceptions\ApiErrorException;
use App\Models\ApprovalRequest;
use App\Models\ProjectTimesheet;
use App\Support\Projects\ProjectTimesheetHrmValidator;
use Illuminate\Support\Facades\DB;

/**
 * Transisi timesheet proyek: submit, approve, reject, delete (T4C-PR2, #1083).
 *
 * - Setiap transisi mengunci baris timesheet lalu memeriksa ulang status di dalam transaksi.
 * - Submit: draft|rejected -> submitted. Bila ada ApprovalFlow aktif untuk `project_timesheet`, request
 *   approval dibuat dan keputusan dicerminkan listener; bila tidak, timesheet menunggu approve/reject langsung.
 * - Approve/reject langsung hanya tanpa approval request aktif dan SELALU menegakkan EnforcesApprovalSoD
 *   (pengaju dan karyawan pemilik dilarang).
 */
class ProjectTimesheetWorkflowAction
{
    private const ACTIVE_APPROVAL_STATUSES = ['pending', 'in_progress'];

    public function __construct(
        private readonly TriggerApprovalAction $triggerApproval,
        private readonly ProjectTimesheetHrmValidator $hrm,
    ) {}

    public static function assertEditable(ProjectTimesheet $timesheet): void
    {
        if (! $timesheet->isEditable()) {
            throw ApiErrorException::translated(422, 'project_timesheet.not_editable', 'project_timesheet.not_editable');
        }
    }

    public function submit(ProjectTimesheet $timesheet, int $userId): ProjectTimesheet
    {
        return DB::transaction(function () use ($timesheet, $userId): ProjectTimesheet {
            $locked = $this->lock($timesheet);

            self::assertEditable($locked);

            if (! $locked->entries()->exists()) {
                throw ApiErrorException::translated(422, 'project_timesheet.no_entries', 'project_timesheet.no_entries');
            }

            // Cuti bisa disetujui setelah draft dibuat: periksa ulang saat diajukan (hanya membaca HRM).
            $this->hrm->applyToEntries($locked, ProjectTimesheetHrmValidator::strictMode(null));

            $locked->update([
                'status' => ProjectTimesheet::STATUS_SUBMITTED,
                'submitted_by' => $userId,
                'submitted_at' => now(),
                'approved_by' => null,
                'approved_at' => null,
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
            ]);

            // Tanpa flow aktif, hasilnya null dan timesheet menunggu keputusan langsung.
            $this->triggerApproval->execute($locked, []);

            return $locked->refresh()->load(ProjectTimesheet::RESOURCE_RELATIONS);
        });
    }

    public function approve(ProjectTimesheet $timesheet, int $approverId): ProjectTimesheet
    {
        return DB::transaction(function () use ($timesheet, $approverId): ProjectTimesheet {
            $locked = $this->lockDecidable($timesheet, $approverId);

            $locked->update([
                'status' => ProjectTimesheet::STATUS_APPROVED,
                'approved_by' => $approverId,
                'approved_at' => now(),
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
            ]);

            return $locked->refresh()->load(ProjectTimesheet::RESOURCE_RELATIONS);
        });
    }

    public function reject(ProjectTimesheet $timesheet, int $approverId, string $reason): ProjectTimesheet
    {
        return DB::transaction(function () use ($timesheet, $approverId, $reason): ProjectTimesheet {
            $locked = $this->lockDecidable($timesheet, $approverId);

            $locked->update([
                'status' => ProjectTimesheet::STATUS_REJECTED,
                'approved_by' => null,
                'approved_at' => null,
                'rejected_by' => $approverId,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);

            return $locked->refresh()->load(ProjectTimesheet::RESOURCE_RELATIONS);
        });
    }

    public function delete(ProjectTimesheet $timesheet): void
    {
        DB::transaction(function () use ($timesheet): void {
            $locked = $this->lock($timesheet);

            if ($locked->status !== ProjectTimesheet::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'project_timesheet.not_draft', 'project_timesheet.not_draft');
            }

            $locked->delete();
        });
    }

    private function lock(ProjectTimesheet $timesheet): ProjectTimesheet
    {
        /** @var ProjectTimesheet $locked */
        $locked = ProjectTimesheet::query()->whereKey($timesheet->id)->lockForUpdate()->firstOrFail();

        return $locked;
    }

    /**
     * Timesheet terkunci yang siap diputuskan langsung: berstatus submitted, tanpa approval request
     * aktif, dan pemutus bukan pihak yang dilarang SoD.
     */
    private function lockDecidable(ProjectTimesheet $timesheet, int $approverId): ProjectTimesheet
    {
        $locked = $this->lock($timesheet);

        if ($locked->status !== ProjectTimesheet::STATUS_SUBMITTED) {
            throw ApiErrorException::translated(422, 'project_timesheet.not_submitted', 'project_timesheet.not_submitted');
        }

        $hasActiveFlow = ApprovalRequest::query()
            ->where('approvable_type', $locked->getMorphClass())
            ->where('approvable_id', $locked->id)
            ->whereIn('status', self::ACTIVE_APPROVAL_STATUSES)
            ->exists();

        if ($hasActiveFlow) {
            throw ApiErrorException::translated(422, 'project_timesheet.approval_flow_active', 'project_timesheet.approval_flow_active');
        }

        if (in_array($approverId, $locked->forbidsSelfApprovalUserIds(), true)) {
            throw ApiErrorException::translated(403, 'approval.self_approval_forbidden', 'approval.self_approval_forbidden');
        }

        return $locked;
    }
}
