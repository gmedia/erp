<?php

/**
 * Support ticket permissions (#2291). Matches `2027_06_20_000200_add_support_ticket_permissions`.
 * Not auto-granted to any role or permission preset.
 */
return [
    [
        'name' => 'support_ticket',
        'display_name' => 'Support Tickets',
        'child' => [
            ['name' => 'support_ticket.create', 'display_name' => 'Create Support Tickets', 'child' => []],
            ['name' => 'support_ticket.manage', 'display_name' => 'Manage Support Tickets', 'child' => []],
            ['name' => 'support_ticket.manage_routing', 'display_name' => 'Manage Support Ticket Routing Rules', 'child' => []],
            ['name' => 'support_ticket.view_escalations', 'display_name' => 'View Support Ticket Escalations', 'child' => []],
        ],
    ],
];
