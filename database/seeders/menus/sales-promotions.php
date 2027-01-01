<?php

/**
 * Menu Deterministic Sales Promotions & Coupon Engine (#2302).
 * Dimuat otomatis oleh MenuSeeder melalui `LoadsModularDefinitions`.
 */
return [
    [
        'name' => 'sales_promotions',
        'display_name' => 'Sales Promotions',
        'permissions' => [
            'sales_promotion',
            'sales_promotion.create',
            'sales_promotion.edit',
            'sales_promotion.delete',
            'sales_promotion.redeem',
        ],
        'icon' => 'Tags',
        'url' => 'sales-promotions',
        'child' => [],
    ],
];
