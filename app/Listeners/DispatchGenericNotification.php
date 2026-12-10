<?php

namespace App\Listeners;

use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestCreated;
use App\Events\ApprovalRequestRejected;
use App\Models\ApprovalRequest;
use App\Models\CashAdvance;
use App\Models\ExpenseClaim;
use App\Models\IntercompanyTransaction;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\PettyCashTransaction;
use App\Models\ProductionOrder;
use App\Models\ProjectTimesheet;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\VehicleLoan;
use App\Notifiables\ApprovalEvent;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Schema;

class DispatchGenericNotification
{
    public function __construct(private readonly NotificationService $service)
    {
        // Intentionally empty. Dependencies are assigned via promoted properties.
    }

    public function handleCreated(ApprovalRequestCreated $event): void
    {
        $request = $event->approvalRequest;
        $request->loadMissing('steps.flowStep');

        $approvers = collect();

        foreach ($request->steps as $step) {
            if ($step->status !== 'pending') {
                continue;
            }

            $flowStep = $step->flowStep;

            if ($flowStep->approver_type === 'user' && $flowStep->user) {
                $approvers->put($flowStep->user->id, $flowStep->user);
            }
        }

        if ($approvers->isEmpty()) {
            return;
        }

        $this->service->send(new ApprovalEvent(
            'approval.request.created',
            $request,
            $approvers,
            [
                'title' => 'New approval request waiting for you',
                'body' => $this->approvableLabel($request) . ' needs your review.',
            ],
            '/my-approvals',
        ));
    }

    public function handleApproved(ApprovalRequestApproved $event): void
    {
        if (! $event->final) {
            return;
        }

        $request = $event->approvalRequest;
        $submitter = $request->submitter;

        $this->service->send(new ApprovalEvent(
            'approval.request.approved',
            $request,
            collect([$submitter->id => $submitter]),
            [
                'title' => 'Your request was approved',
                'body' => $this->approvableLabel($request) . ' has been approved.',
            ],
            $this->targetUrlFor($request),
        ));
    }

    public function handleRejected(ApprovalRequestRejected $event): void
    {
        $request = $event->approvalRequest;
        $submitter = $request->submitter;

        $this->service->send(new ApprovalEvent(
            'approval.request.rejected',
            $request,
            collect([$submitter->id => $submitter]),
            [
                'title' => 'Your request was rejected',
                'body' => $this->approvableLabel($request)
                    . ' was rejected. Reason: ' . $event->reason,
            ],
            $this->targetUrlFor($request),
        ));
    }

    public function handle(ApprovalRequestCreated|ApprovalRequestApproved|ApprovalRequestRejected $event): void
    {
        match (true) {
            $event instanceof ApprovalRequestCreated => $this->handleCreated($event),
            $event instanceof ApprovalRequestApproved => $this->handleApproved($event),
            $event instanceof ApprovalRequestRejected => $this->handleRejected($event),
        };
    }

    private function approvableLabel(ApprovalRequest $request): string
    {
        return class_basename($request->approvable_type) . ' #' . $request->approvable_id;
    }

    private function targetUrlFor(ApprovalRequest $request): string
    {
        if ($request->approvable_type === VehicleLoan::class) {
            if (Schema::hasColumn('vehicle_loans', 'ulid')) {
                $ulid = VehicleLoan::query()->whereKey($request->approvable_id)->value('ulid');

                if (is_string($ulid) && $ulid !== '') {
                    return "/vehicle-loans/{$ulid}";
                }
            }

            return '/vehicle-loans/' . $request->approvable_id;
        }

        if ($request->approvable_type === LeaveRequest::class) {
            $ulid = LeaveRequest::query()->whereKey($request->approvable_id)->value('ulid');

            if (is_string($ulid) && $ulid !== '') {
                return "/hr/leaves/{$ulid}";
            }
        }

        if ($request->approvable_type === OvertimeRequest::class) {
            $ulid = OvertimeRequest::query()->whereKey($request->approvable_id)->value('ulid');

            if (is_string($ulid) && $ulid !== '') {
                return "/hr/overtime/{$ulid}";
            }
        }

        if ($request->approvable_type === PayrollRun::class) {
            $ulid = PayrollRun::query()->whereKey($request->approvable_id)->value('ulid');

            if (is_string($ulid) && $ulid !== '') {
                return "/hr/payroll-runs/{$ulid}";
            }
        }

        if ($request->approvable_type === PettyCashTransaction::class) {
            $ulid = PettyCashTransaction::query()->whereKey($request->approvable_id)->value('ulid');

            if (is_string($ulid) && $ulid !== '') {
                return "/petty-cash/{$ulid}";
            }
        }

        if ($request->approvable_type === CashAdvance::class) {
            $ulid = CashAdvance::query()->whereKey($request->approvable_id)->value('ulid');

            if (is_string($ulid) && $ulid !== '') {
                return "/cash-advances/{$ulid}";
            }
        }

        if ($request->approvable_type === ExpenseClaim::class) {
            $ulid = ExpenseClaim::query()->whereKey($request->approvable_id)->value('ulid');

            if (is_string($ulid) && $ulid !== '') {
                return "/expense-claims/{$ulid}";
            }
        }

        if ($request->approvable_type === ProductionOrder::class) {
            $ulid = ProductionOrder::query()->whereKey($request->approvable_id)->value('ulid');

            if (is_string($ulid) && $ulid !== '') {
                return "/manufacturing/production-orders/{$ulid}";
            }
        }

        if ($request->approvable_type === ProjectTimesheet::class) {
            $ulid = ProjectTimesheet::query()->whereKey($request->approvable_id)->value('ulid');

            if (is_string($ulid) && $ulid !== '') {
                return "/projects/timesheets/{$ulid}";
            }
        }

        if ($request->approvable_type === PurchaseRequest::class) {
            $ulid = PurchaseRequest::query()->whereKey($request->approvable_id)->value('ulid');

            if (is_string($ulid) && $ulid !== '') {
                return "/purchase-requests/{$ulid}";
            }
        }

        if ($request->approvable_type === PurchaseOrder::class) {
            $ulid = PurchaseOrder::query()->whereKey($request->approvable_id)->value('ulid');

            if (is_string($ulid) && $ulid !== '') {
                return "/purchase-orders/{$ulid}";
            }
        }

        if ($request->approvable_type === IntercompanyTransaction::class) {
            $ulid = IntercompanyTransaction::query()->whereKey($request->approvable_id)->value('ulid');

            if (is_string($ulid) && $ulid !== '') {
                return "/accounting/intercompany/{$ulid}";
            }
        }

        return '/my-approvals';
    }
}
