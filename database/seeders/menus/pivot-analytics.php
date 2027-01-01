<?php

/**
 * Menu Pivot Analytics (#2308).
 * Dimuat otomatis oleh MenuSeeder melalui `LoadsModularDefinitions`; memakai izin laporan
 * existing `financial_dashboard` (tidak ada migrasi izin baru).
 */
return [
    [
        'name' => 'pivot_analytics',
        'display_name' => 'Pivot Analytics',
        'permissions' => [
            'financial_dashboard',
        ],
        'icon' => 'BarChart3',
        'url' => 'reports/pivot-analytics',
        'child' => [],
    ],
];
