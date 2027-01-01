<?php

/**
 * Menu laporan peramalan permintaan (#2294). Dimuat otomatis oleh MenuSeeder.
 * Memakai izin inventaris existing `stock_monitor` agar tidak perlu migrasi izin baru.
 */
return [
    [
        'name' => 'demand_forecast',
        'display_name' => 'Demand Forecast',
        'permissions' => ['stock_monitor'],
        'icon' => 'TrendingUp',
        'url' => 'reports/demand-forecast',
        'child' => [],
    ],
];
