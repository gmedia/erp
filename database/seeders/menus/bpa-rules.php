<?php

/**
 * Menu Visual BPA Rules (T8B-BPA3, #1644).
 * Dimuat otomatis oleh MenuSeeder melalui `LoadsModularDefinitions`; izin `bpa_rule*`
 * sudah dibuat oleh migrasi/seeder #1636.
 */
return [
    [
        'name' => 'bpa_rules',
        'display_name' => 'BPA Rules',
        'permissions' => [
            'bpa_rule',
            'bpa_rule.create',
            'bpa_rule.edit',
            'bpa_rule.delete',
        ],
        'icon' => 'GitBranch',
        'url' => 'bpa-rules',
        'child' => [],
    ],
];
