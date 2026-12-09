<?php

namespace Database\Seeders\Concerns;

use App\Models\ApprovalFlow;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use Illuminate\Database\Eloquent\Model;

/**
 * Membuat jejak ApprovalRequest + langkahnya untuk dokumen demo yang sudah melewati alur persetujuan.
 * Idempoten: kunci = (approvable_type, approvable_id) dan (permintaan, langkah alur).
 */
trait SeedsApprovalRequests
{
    protected function activeFlowFor(string $approvableType): ?ApprovalFlow
    {
        $flow = ApprovalFlow::query()
            ->where('approvable_type', $approvableType)
            ->where('is_active', true)
            ->with('steps')
            ->orderByDesc('id')
            ->first();

        return $flow !== null && $flow->steps->isNotEmpty() ? $flow : null;
    }

    /**
     * @param  string  $status  pending|approved|rejected
     */
    protected function seedApprovalRequest(
        Model $entity,
        ApprovalFlow $flow,
        string $status,
        int $submittedBy,
        ?int $branchId,
        ?string $comments = null,
    ): ApprovalRequest {
        $isFinal = $status !== 'pending';

        $request = ApprovalRequest::query()->updateOrCreate(
            ['approvable_type' => $entity->getMorphClass(), 'approvable_id' => $entity->getKey()],
            [
                'approval_flow_id' => $flow->id,
                'branch_id' => $branchId,
                'current_step_order' => $status === 'approved' ? (int) $flow->steps->max('step_order') : 1,
                'status' => $status,
                'submitted_by' => $submittedBy,
                'submitted_at' => now()->subDays(3),
                'completed_at' => $isFinal ? now()->subDays(2) : null,
            ],
        );

        foreach ($flow->steps->values() as $index => $step) {
            $this->seedApprovalStep($request, $step->id, $step->step_order, $step->approver_user_id, $status, $index, $comments);
        }

        return $request;
    }

    private function seedApprovalStep(
        ApprovalRequest $request,
        int $flowStepId,
        int $stepOrder,
        ?int $approverUserId,
        string $status,
        int $index,
        ?string $comments,
    ): void {
        $stepStatus = match (true) {
            $status === 'approved' => 'approved',
            $status === 'rejected' && $index === 0 => 'rejected',
            $status === 'rejected' => 'skipped',
            default => 'pending',
        };
        $acted = in_array($stepStatus, ['approved', 'rejected'], true);

        ApprovalRequestStep::query()->updateOrCreate(
            ['approval_request_id' => $request->id, 'approval_flow_step_id' => $flowStepId],
            [
                'step_order' => $stepOrder,
                'status' => $stepStatus,
                'acted_by' => $acted ? $approverUserId : null,
                'action' => $acted ? ($stepStatus === 'approved' ? 'approve' : 'reject') : null,
                'comments' => $acted ? $comments : null,
                'acted_at' => $acted ? now()->subDays(2) : null,
            ],
        );
    }
}
