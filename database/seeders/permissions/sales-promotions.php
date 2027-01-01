<?php

/**
 * Izin modul Deterministic Sales Promotions & Coupon Engine (#2302).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `add_sales_promotion_permissions` melakukan `updateOrCreate` yang sama agar instalasi lama
 * tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'sales_promotion',
        'display_name' => 'Sales Promotion',
        'child' => [
            ['name' => 'sales_promotion.create', 'display_name' => 'Create Sales Promotion', 'child' => []],
            ['name' => 'sales_promotion.edit', 'display_name' => 'Edit Sales Promotion', 'child' => []],
            ['name' => 'sales_promotion.delete', 'display_name' => 'Delete Sales Promotion', 'child' => []],
            ['name' => 'sales_promotion.redeem', 'display_name' => 'Redeem Sales Promotion', 'child' => []],
        ],
    ],
];
