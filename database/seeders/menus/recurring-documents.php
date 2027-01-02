<?php

/**
 * Menu Recurring Documents (#2353). Dimuat otomatis oleh MenuSeeder; izin
 * `recurring_document*` dibuat oleh `database/seeders/permissions/recurring-documents.php`
 * dan migrasi #2353. Ikon `CalendarSync` terdaftar di kedua tempat `resources/js/lib/icon-map.ts`.
 */
return [
    [
        'name' => 'recurring_documents',
        'display_name' => 'Recurring Documents',
        'permissions' => [
            'recurring_document',
            'recurring_document.create',
            'recurring_document.edit',
            'recurring_document.delete',
            'recurring_document.run',
        ],
        'icon' => 'CalendarSync',
        'url' => 'recurring-documents',
        'child' => [],
    ],
];
