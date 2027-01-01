<?php

/**
 * Preventive asset maintenance schedule permissions (#2293).
 * Kept in sync with migration `2027_06_21_000200_add_asset_maintenance_schedule_permissions`.
 * Not auto-granted to any preset or role.
 */
return [
    [
        'name' => 'asset_maintenance_schedule',
        'display_name' => 'Asset Maintenance Schedules',
        'child' => [
            ['name' => 'asset_maintenance_schedule.create', 'display_name' => 'Create Asset Maintenance Schedule', 'child' => []],
            ['name' => 'asset_maintenance_schedule.edit', 'display_name' => 'Edit Asset Maintenance Schedule', 'child' => []],
            ['name' => 'asset_maintenance_schedule.delete', 'display_name' => 'Delete Asset Maintenance Schedule', 'child' => []],
        ],
    ],
];
