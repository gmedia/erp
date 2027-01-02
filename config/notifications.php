<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Notification event registry
    |--------------------------------------------------------------------------
    |
    | event_key => ['label' => ..., 'channels' => [...]].
    | Modules reference an event key instead of embedding channel logic.
    | Changes to this registry are picked up by NotificationService.
    |
    */

    'events' => [
        'approval.request.created' => [
            'label' => 'New approval request waiting for you',
            'channels' => ['database', 'mail', 'push'],
        ],
        'approval.request.approved' => [
            'label' => 'Approval request approved',
            'channels' => ['database', 'mail', 'push'],
        ],
        'approval.request.rejected' => [
            'label' => 'Approval request rejected',
            'channels' => ['database', 'mail', 'push'],
        ],
        'security.failed_login_burst' => [
            'label' => 'Repeated failed login attempts',
            'channels' => ['database', 'mail'],
        ],
        'security.two_factor_reset' => [
            'label' => 'Two-factor authentication reset by an administrator',
            'channels' => ['database', 'mail'],
        ],
        'vehicle_loan.pickup.due' => [
            'label' => 'Vehicle pickup scheduled',
            'channels' => ['database', 'push'],
        ],
        'vehicle_loan.return.due' => [
            'label' => 'Vehicle return due',
            'channels' => ['database', 'push'],
        ],
        'system_health.status.changed' => [
            'label' => 'System health status changed',
            'channels' => ['database', 'mail'],
        ],
        'system_health.backup.failed' => [
            'label' => 'Scheduled backup failed',
            'channels' => ['database', 'mail'],
        ],
        'asset_maintenance.scheduled' => [
            'label' => 'Preventive asset maintenance scheduled',
            'channels' => ['database'],
        ],
        'support_ticket.sla_escalated' => [
            'label' => 'Support ticket SLA escalation',
            'channels' => ['database'],
        ],
        'budget.threshold_alert' => [
            'label' => 'Budget threshold alert',
            'channels' => ['database'],
        ],
    ],

    'push' => [
        'driver' => env('PUSH_DRIVER', 'log'),
    ],
];
