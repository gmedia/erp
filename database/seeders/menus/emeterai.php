<?php

/**
 * Menu e-Meterai (T7B2-PR5, #1624).
 * Dimuat otomatis oleh MenuSeeder melalui `LoadsModularDefinitions`; izin dibuat oleh
 * `database/seeders/permissions/emeterai.php`.
 */
return [
    [
        'name' => 'emeterai',
        'display_name' => 'e-Meterai',
        'permissions' => [
            'emeterai',
            'emeterai.manage',
            'emeterai.stamp',
            'emeterai.void',
        ],
        'icon' => 'FileSignature',
        'url' => 'emeterai',
        'child' => [],
    ],
];
