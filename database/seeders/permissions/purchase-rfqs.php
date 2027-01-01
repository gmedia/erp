<?php

/**
 * Izin modul Purchase RFQ / perbandingan penawaran (#2300).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `add_purchase_rfq_permissions` membuat baris yang sama untuk instalasi lama.
 */
return [
    [
        'name' => 'purchase_rfq',
        'display_name' => 'Purchase RFQ',
        'child' => [
            ['name' => 'purchase_rfq.create', 'display_name' => 'Create Purchase RFQ', 'child' => []],
            ['name' => 'purchase_rfq.edit', 'display_name' => 'Edit Purchase RFQ', 'child' => []],
            ['name' => 'purchase_rfq.delete', 'display_name' => 'Delete Purchase RFQ', 'child' => []],
            ['name' => 'purchase_rfq.award', 'display_name' => 'Award Purchase RFQ', 'child' => []],
        ],
    ],
];
