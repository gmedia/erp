<?php

namespace App\Providers;

use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestCreated;
use App\Events\ApprovalRequestRejected;
use App\Listeners\DispatchGenericNotification;
use App\Listeners\MirrorCashAdvanceApprovalStatus;
use App\Listeners\MirrorExpenseClaimApprovalStatus;
use App\Listeners\MirrorIntercompanyApprovalStatus;
use App\Listeners\MirrorLeaveApprovalStatus;
use App\Listeners\MirrorOvertimeApprovalStatus;
use App\Listeners\MirrorPayrollRunApprovalStatus;
use App\Listeners\MirrorPettyCashApprovalStatus;
use App\Listeners\MirrorProductionOrderApprovalStatus;
use App\Listeners\MirrorProjectTimesheetApprovalStatus;
use App\Listeners\MirrorPurchaseOrderApprovalStatus;
use App\Listeners\MirrorPurchaseRequestApprovalStatus;
use App\Listeners\MirrorVehicleLoanApprovalStatus;
use App\Listeners\SecurityLogAuthListener;
use App\Models\CustomerInvoice;
use App\Models\DeliveryOrder;
use App\Models\IntercompanyTransaction;
use App\Models\ProductionOrder;
use App\Models\SalesOrder;
use App\Models\SubscriptionBillingRecord;
use App\Observers\DomainWebhookBridgeObserver;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event to listener mappings for the application.
     *
     * @var array<class-string, array<int, class-string>>
     */
    /**
     * @var list<class-string>
     */
    protected $subscribe = [
        SecurityLogAuthListener::class,
    ];

    /**
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],
        ApprovalRequestCreated::class => [
            DispatchGenericNotification::class,
        ],
        ApprovalRequestApproved::class => [
            DispatchGenericNotification::class,
            MirrorVehicleLoanApprovalStatus::class,
            MirrorPurchaseRequestApprovalStatus::class,
            MirrorPurchaseOrderApprovalStatus::class,
            MirrorLeaveApprovalStatus::class,
            MirrorPettyCashApprovalStatus::class,
            MirrorOvertimeApprovalStatus::class,
            MirrorPayrollRunApprovalStatus::class,
            MirrorCashAdvanceApprovalStatus::class,
            MirrorExpenseClaimApprovalStatus::class,
            MirrorProductionOrderApprovalStatus::class,
            MirrorProjectTimesheetApprovalStatus::class,
            MirrorIntercompanyApprovalStatus::class,
        ],
        ApprovalRequestRejected::class => [
            DispatchGenericNotification::class,
            MirrorVehicleLoanApprovalStatus::class,
            MirrorPurchaseRequestApprovalStatus::class,
            MirrorPurchaseOrderApprovalStatus::class,
            MirrorLeaveApprovalStatus::class,
            MirrorPettyCashApprovalStatus::class,
            MirrorOvertimeApprovalStatus::class,
            MirrorPayrollRunApprovalStatus::class,
            MirrorCashAdvanceApprovalStatus::class,
            MirrorExpenseClaimApprovalStatus::class,
            MirrorProductionOrderApprovalStatus::class,
            MirrorProjectTimesheetApprovalStatus::class,
            MirrorIntercompanyApprovalStatus::class,
        ],
    ];

    /**
     * Jembatan event domain -> webhook (T4E-PR3, #1122). Observer hanya mengantre pengiriman (afterCommit).
     * Milestone proyek dipicu eksplisit dari BillProjectAction (UPDATE massal tidak memicu event model).
     *
     * @var array<class-string, class-string|array<int, class-string>>
     */
    protected $observers = [
        SalesOrder::class => DomainWebhookBridgeObserver::class,
        DeliveryOrder::class => DomainWebhookBridgeObserver::class,
        CustomerInvoice::class => DomainWebhookBridgeObserver::class,
        SubscriptionBillingRecord::class => DomainWebhookBridgeObserver::class,
        ProductionOrder::class => DomainWebhookBridgeObserver::class,
        IntercompanyTransaction::class => DomainWebhookBridgeObserver::class,
    ];
}
