<?php

/**
 * Izin modul Proactive Financial Anomaly Guard (T8A-PR4, #1655).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `create_financial_anomaly_alerts_table` melakukan `updateOrCreate` yang sama agar
 * instalasi lama tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'anomaly_alert',
        'display_name' => 'Financial Anomaly Alerts',
        'child' => [
            ['name' => 'anomaly_alert.view', 'display_name' => 'View Financial Anomaly Alerts', 'child' => []],
            ['name' => 'anomaly_alert.scan', 'display_name' => 'Scan Financial Anomalies', 'child' => []],
            ['name' => 'anomaly_alert.resolve', 'display_name' => 'Resolve Financial Anomaly Alerts', 'child' => []],
        ],
    ],
];
