<?php

/**
 * Menu Blanket Purchase Agreements (#2304). Dimuat otomatis oleh MenuSeeder; izin
 * `blanket_agreement*` dibuat oleh `database/seeders/permissions/blanket-agreements.php`
 * dan migrasi #2304. Ikon `Handshake` terdaftar di kedua tempat `resources/js/lib/icon-map.ts`.
 */
return [
    [
        'name' => 'blanket_agreements',
        'display_name' => 'Blanket Purchase Agreements',
        'permissions' => [
            'blanket_agreement',
            'blanket_agreement.create',
            'blanket_agreement.edit',
            'blanket_agreement.delete',
            'blanket_agreement.activate',
            'blanket_agreement.release',
            'blanket_agreement.close',
        ],
        'icon' => 'Handshake',
        'url' => 'blanket-agreements',
        'child' => [],
    ],
];
