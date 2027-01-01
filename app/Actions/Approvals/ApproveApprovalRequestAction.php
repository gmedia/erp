<?php

namespace App\Actions\Approvals;

use App\Contracts\EnforcesApprovalSoD;
use App\Events\ApprovalRequestApproved;
use App\Exceptions\ApiErrorException;
use App\Models\ApprovalAuditLog;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\PettyCashTransaction;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Services\Budget\BudgetCommitmentChecker;
use Illuminate\Support\Facades\DB;

class ApproveApprovalRequestAction
{
    public function execute(
        ApprovalRequest $approvalRequest,
        ApprovalRequestStep $currentStep,
        int $userId,
        ?string $comments,
    ): void {
        DB::transaction(function () use ($approvalRequest, $currentStep, $userId, $comments): void {
            $this->assertNotSelfApproval($approvalRequest, $userId);

            app(ResolveApprovalStepActorAction::class)
                ->recordDecision($currentStep, $userId, 'approve', $comments);

            ApprovalAuditLog::create([
                'approval_request_id' => $approvalRequest->id,
                'approvable_type' => $approvalRequest->approvable_type,
                'approvable_id' => $approvalRequest->approvable_id,
                'event' => 'step_approved',
                'actor_user_id' => $userId,
                'step_order' => $currentStep->step_order,
                'metadata' => json_encode(['comments' => $comments]),
            ]);

            /** @var ApprovalRequestStep|null $nextStep */
            $nextStep = $approvalRequest->steps()
                ->where('step_order', '>', $currentStep->step_order)
                ->orderBy('step_order', 'asc')
                ->first();

            if ($nextStep instanceof ApprovalRequestStep) {
                $approvalRequest->update([
                    'current_step_order' => $nextStep->step_order,
                    'status' => 'in_progress',
                ]);

                DB::afterCommit(fn () => ApprovalRequestApproved::dispatch($approvalRequest, $userId, false));

                return;
            }

            $approvable = $approvalRequest->approvable;
            $budgetWarnings = [];

            if ($approvable instanceof PurchaseRequest || $approvable instanceof PurchaseOrder) {
                $budgetWarnings = app(BudgetCommitmentChecker::class)->evaluateForDocument($approvable)['warnings'];
            }

            $approvalRequest->update([
                'status' => 'approved',
                'completed_at' => now(),
            ]);

            $completedMetadata = $budgetWarnings !== [] ? ['budget_warnings' => $budgetWarnings] : [];

            ApprovalAuditLog::create([
                'approval_request_id' => $approvalRequest->id,
                'approvable_type' => $approvalRequest->approvable_type,
                'approvable_id' => $approvalRequest->approvable_id,
                'event' => 'completed',
                'actor_user_id' => $userId,
                'metadata' => json_encode($completedMetadata),
            ]);

            DB::afterCommit(fn () => ApprovalRequestApproved::dispatch($approvalRequest, $userId, true));
        });
    }

    /**
     * Defense-in-depth SoD (EnforcesApprovalSoD) di dalam transaksi DB.
     */
    private function assertNotSelfApproval(ApprovalRequest $approvalRequest, int $userId): void
    {
        $approvable = $approvalRequest->approvable;

        if (! $approvable instanceof EnforcesApprovalSoD) {
            return;
        }

        $forbidden = in_array($userId, $approvable->forbidsSelfApprovalUserIds(), true)
            || (int) $approvalRequest->submitted_by === $userId;

        if (! $forbidden) {
            return;
        }

        $key = $approvable instanceof PettyCashTransaction
            ? 'treasury.self_approval_forbidden'
            : 'approval.self_approval_forbidden';

        throw ApiErrorException::translated(403, $key, $key);
    }
}
