<?php

/**
 * Menu migrasi data / cutover terpandu (T7A-PR5, #1606).
 * Dimuat otomatis oleh MenuSeeder melalui `LoadsModularDefinitions`; izin dibuat oleh
 * `database/seeders/permissions/data-migration.php`.
 */
return [
    [
        'name' => 'data_migration',
        'display_name' => 'Data Migration',
        'permissions' => [
            'data_migration',
            'data_migration.create',
            'data_migration.commit',
            'data_migration.rollback',
        ],
        'icon' => 'Database',
        'url' => 'settings/data-migration',
        'child' => [],
    ],
];
