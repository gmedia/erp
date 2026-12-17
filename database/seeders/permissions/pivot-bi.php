<?php

/**
 * Izin modul Scheduled Pivot BI (T8B-BI1, #1648).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `create_pivot_report_schedules_tables` melakukan `updateOrCreate` yang sama agar
 * instalasi lama tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'pivot_report',
        'display_name' => 'Pivot Report',
        'child' => [
            ['name' => 'pivot_report.schedule', 'display_name' => 'Schedule Pivot Report', 'child' => []],
        ],
    ],
];
