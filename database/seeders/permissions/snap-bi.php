<?php

/**
 * Izin modul SNAP BI Bank Connector (T7B2-PR2, #1621).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `create_snap_bi_tables_and_permissions` melakukan `updateOrCreate` yang sama agar
 * instalasi lama tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'snap_bi',
        'display_name' => 'SNAP BI Bank Connector',
        'child' => [
            ['name' => 'snap_bi.manage', 'display_name' => 'Manage SNAP BI Connections', 'child' => []],
            ['name' => 'snap_bi.sync', 'display_name' => 'Sync SNAP BI Bank Statement', 'child' => []],
        ],
    ],
];
