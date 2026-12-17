<?php

/**
 * Menu konektor Bank Indonesia SNAP BI (T7B2-PR3, #1622).
 * Dimuat otomatis oleh MenuSeeder melalui `LoadsModularDefinitions`; izin `snap_bi*`
 * sudah dibuat oleh migrasi/seeder PR2 (#1621).
 */
return [
    [
        'name' => 'snap_bi',
        'display_name' => 'SNAP BI',
        'permissions' => [
            'snap_bi',
            'snap_bi.manage',
            'snap_bi.sync',
        ],
        'icon' => 'Building2',
        'url' => 'snap-bi',
        'child' => [],
    ],
];
