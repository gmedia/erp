<?php

/**
 * Menu PLM / Engineering Change Orders (T9B-PR6, #1687).
 * Dimuat otomatis oleh MenuSeeder melalui `LoadsModularDefinitions`; izin `plm_eco*`
 * dibuat oleh `database/seeders/permissions/plm-eco.php` dan migrasi
 * `2027_05_11_000350_add_plm_eco_permissions`.
 *
 * `MenuResource` menambahkan awalan "/" pada `url`, sehingga nilai `plm-eco`
 * diekspos sebagai URL publik `/plm-eco`.
 */
return [
    [
        'name' => 'plm-eco',
        'display_name' => 'Engineering Change Orders',
        'permissions' => [
            'plm_eco',
            'plm_eco.create',
            'plm_eco.edit',
            'plm_eco.approve',
            'plm_eco.apply',
            'plm_eco.delete',
        ],
        'icon' => 'GitCompareArrows',
        'url' => 'plm-eco',
        'child' => [],
    ],
];
