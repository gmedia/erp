<?php

/**
 * Menu Finite Capacity Scheduling / CRP (T9B-PR2, #1680).
 * Dimuat otomatis oleh MenuSeeder melalui `LoadsModularDefinitions`; izin `finite_crp*`
 * sudah dibuat oleh migrasi/seeder #1676.
 */
return [
    [
        'name' => 'finite_crp',
        'display_name' => 'Finite Capacity Scheduling',
        'permissions' => [
            'finite_crp',
            'finite_crp.create',
            'finite_crp.apply',
            'finite_crp.delete',
        ],
        'icon' => 'CalendarClock',
        'url' => 'finite-crp',
        'child' => [],
    ],
];
