<?php

/**
 * Preventive asset maintenance schedules menu (#2293).
 * Loaded automatically by MenuSeeder and nested under the `asset` parent menu.
 */
return [
    [
        'name' => 'asset_maintenance_schedule',
        'display_name' => 'Maintenance Schedules',
        'parent' => 'asset',
        'permissions' => [
            'asset_maintenance_schedule',
            'asset_maintenance_schedule.create',
            'asset_maintenance_schedule.edit',
            'asset_maintenance_schedule.delete',
        ],
        'icon' => 'CalendarClock',
        'url' => 'asset-maintenance-schedules',
        'child' => [],
    ],
];
