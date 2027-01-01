<?php

/**
 * Menu Purchase RFQ / perbandingan penawaran (#2300).
 * Dimuat otomatis oleh MenuSeeder melalui `LoadsModularDefinitions`; izin `purchase_rfq*`
 * dibuat oleh `database/seeders/permissions/purchase-rfqs.php` dan migrasi
 * `2027_06_23_000200_add_purchase_rfq_permissions`.
 */
return [
    [
        'name' => 'purchase_rfqs',
        'display_name' => 'Purchase RFQs',
        'permissions' => [
            'purchase_rfq',
            'purchase_rfq.create',
            'purchase_rfq.edit',
            'purchase_rfq.delete',
            'purchase_rfq.award',
        ],
        'icon' => 'GitCompareArrows',
        'url' => 'purchase-rfqs',
        'child' => [],
    ],
];
