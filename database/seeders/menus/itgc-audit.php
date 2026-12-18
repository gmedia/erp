<?php

/**
 * Menu Bukti Audit ITGC 5-kontrol (T9C-PR6, #1689).
 * Dimuat otomatis oleh MenuSeeder melalui `LoadsModularDefinitions`; izin `itgc_audit*`
 * dibuat oleh `database/seeders/permissions/itgc-audit.php` dan migrasi #1686.
 */
return [
    [
        'name' => 'itgc-audit',
        'display_name' => 'ITGC Audit Evidence',
        'permissions' => [
            'itgc_audit',
            'itgc_audit.generate',
            'itgc_audit.export',
            'itgc_audit.delete',
        ],
        'icon' => 'ShieldCheck',
        'url' => '/itgc-audit',
        'child' => [],
    ],
];
