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
use Illuminate\Support\Str;

class DispatchGenericNotification
{
    /**
     * Jenis dokumen yang memiliki label terjemahan notifications.approvable.{key}.
     *
     * @var list<string>
     */
    private const APPROVABLE_LABEL_KEYS = [
        'cash_advance',
        'expense_claim',
        'intercompany_transaction',
        'leave_request',
        'overtime_request',
        'payroll_run',
        'petty_cash_transaction',
        'production_order',
        'project_timesheet',
        'purchase_order',
        'purchase_request',
        'vehicle_loan',
    ];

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
                'title' => __('notifications.approval.created.title'),
                'body' => __('notifications.approval.created.body', [
                    'label' => $this->approvableLabel($request),
                ]),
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
                'title' => __('notifications.approval.approved.title'),
                'body' => __('notifications.approval.approved.body', [
                    'label' => $this->approvableLabel($request),
                ]),
            ],
            $this->targetUrlFor($request),
        ));
    }

    public function handleRejected(ApprovalRequestRejected $event): void
    {
        $request = $event->approvalRequest;
        $submitter = $request->submitter;
        $reason = trim($event->reason);

        $this->service->send(new ApprovalEvent(
            'approval.request.rejected',
            $request,
            collect([$submitter->id => $submitter]),
            [
                'title' => __('notifications.approval.rejected.title'),
                'body' => __('notifications.approval.rejected.body', [
                    'label' => $this->approvableLabel($request),
                    'reason' => $reason !== '' ? $reason : __('notifications.approval.no_reason'),
                ]),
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
        $key = Str::snake(class_basename((string) $request->approvable_type));

        $typeLabel = in_array($key, self::APPROVABLE_LABEL_KEYS, true)
            ? (string) __('notifications.approvable.' . $key)
            : Str::headline($key);

        return $typeLabel . ' #' . $request->approvable_id;
    }

    private function targetUrlFor(ApprovalRequest $request): string
    {
        if ($request->approvable_type === VehicleLoan::class) {
            $ulid = VehicleLoan::query()->whereKey($request->approvable_id)->value('ulid');

            if (is_string($ulid) && $ulid !== '') {
                return "/vehicle-loans/{$ulid}";
            }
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
