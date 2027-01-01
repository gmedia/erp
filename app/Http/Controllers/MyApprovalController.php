<?php

namespace App\Http\Controllers;

use App\Actions\Approvals\ApproveApprovalRequestAction;
use App\Actions\Approvals\ListMyPendingApprovalsAction;
use App\Actions\Approvals\RejectApprovalRequestAction;
use App\Actions\Approvals\ResolveApprovalStepActorAction;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\MyApprovals\ApproveMyApprovalRequest;
use App\Http\Requests\MyApprovals\RejectMyApprovalRequest;
use App\Models\ApprovalAuditLog;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class MyApprovalController extends Controller
{
    public function index(Request $request, ListMyPendingApprovalsAction $action): JsonResponse
    {
        $inbox = $action->execute($request->user());

        return response()->json([
            'pending' => $inbox['pending'],
            'approved' => $inbox['approved'],
            'rejected' => $inbox['rejected'],
            'all' => $inbox['all'],
        ]);
    }

    public function approve(
        ApproveMyApprovalRequest $request,
        ApprovalRequest $approvalRequest,
        ApproveApprovalRequestAction $action,
    ): JsonResponse {
        $userId = Auth::id();
        $currentStep = $this->findCurrentPendingAssignedStep($approvalRequest, $userId);

        if (! $currentStep instanceof ApprovalRequestStep) {
            throw ApiErrorException::translated(
                403,
                'my_approval.not_authorized_for_step',
                'my_approval_api.not_authorized_for_step',
            );
        }

        $action->execute($approvalRequest, $currentStep, $userId, $request->validated('comments'));

        $payload = ['message' => __('my_approval_api.approved')];

        if (in_array($approvalRequest->approvable_type, [PurchaseRequest::class, PurchaseOrder::class], true)) {
            $rawMetadata = ApprovalAuditLog::query()
                ->where('approval_request_id', $approvalRequest->id)
                ->where('event', 'completed')
                ->latest('id')
                ->value('metadata');
            $decoded = is_string($rawMetadata) ? json_decode($rawMetadata, true) : $rawMetadata;
            $budgetWarnings = is_array($decoded) ? ($decoded['budget_warnings'] ?? []) : [];

            if (is_array($budgetWarnings) && $budgetWarnings !== []) {
                $payload['budget_warnings'] = $budgetWarnings;
            }
        }

        return response()->json($payload);
    }

    public function reject(
        RejectMyApprovalRequest $request,
        ApprovalRequest $approvalRequest,
        RejectApprovalRequestAction $action,
    ): JsonResponse {
        $userId = Auth::id();
        $currentStep = $this->findCurrentPendingAssignedStep($approvalRequest, $userId);

        if (! $currentStep instanceof ApprovalRequestStep) {
            throw ApiErrorException::translated(
                403,
                'my_approval.not_authorized_for_step',
                'my_approval_api.not_authorized_for_step',
            );
        }

        $action->execute($approvalRequest, $currentStep, $userId, $request->validated('comments'));

        return response()->json(['message' => __('my_approval_api.rejected')]);
    }

    private function findCurrentPendingAssignedStep(
        ApprovalRequest $approvalRequest,
        int $userId,
    ): ?ApprovalRequestStep {
        return app(ResolveApprovalStepActorAction::class)->execute($approvalRequest, $userId);
    }
}
