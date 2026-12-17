<?php

/**
 * Menu Proactive Financial Anomaly Guard (T8A-PR5b, #1658).
 * Dimuat otomatis oleh MenuSeeder melalui `LoadsModularDefinitions`; izin dibuat oleh
 * `database/seeders/permissions/anomaly-alerts.php` dan migrasi
 * `create_financial_anomaly_alerts_table`.
 */
return [
    [
        'name' => 'anomaly_alerts',
        'display_name' => 'Financial Anomaly Alerts',
        'permissions' => [
            'anomaly_alert',
            'anomaly_alert.view',
            'anomaly_alert.scan',
            'anomaly_alert.resolve',
        ],
        'icon' => 'AlertTriangle',
        'url' => 'anomaly-alerts',
        'child' => [],
    ],
];
