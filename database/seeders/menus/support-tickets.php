<?php

/**
 * Support tickets menu drop-in (#2291). Loaded automatically by MenuSeeder via LoadsModularDefinitions.
 */
return [
    [
        'name' => 'support_tickets',
        'display_name' => 'Support Tickets',
        'permissions' => ['support_ticket', 'support_ticket.create', 'support_ticket.manage'],
        'icon' => 'LifeBuoy',
        'url' => 'support-tickets',
        'child' => [],
    ],
];
