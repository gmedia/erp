<?php

/**
 * Izin modul uang muka pelanggan (#2096).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `add_customer_down_payment_permissions` melakukan `updateOrCreate` yang sama agar instalasi lama
 * tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'customer_down_payment',
        'display_name' => 'Customer Down Payment',
        'child' => [
            ['name' => 'customer_down_payment.create', 'display_name' => 'Create Customer Down Payment', 'child' => []],
            ['name' => 'customer_down_payment.edit', 'display_name' => 'Edit Customer Down Payment', 'child' => []],
            ['name' => 'customer_down_payment.delete', 'display_name' => 'Delete Customer Down Payment', 'child' => []],
        ],
    ],
];
