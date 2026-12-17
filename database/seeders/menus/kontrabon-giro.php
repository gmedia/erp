<?php

/**
 * Menu drop-in Kontrabon & Giro Mundur (T7B1-PR5, #1591).
 * Dimuat otomatis oleh MenuSeeder melalui `LoadsModularDefinitions`.
 */
return [
    [
        'name' => 'kontrabon',
        'display_name' => 'Kontrabon',
        'permissions' => [
            'kontrabon',
            'kontrabon.create',
            'kontrabon.edit',
            'kontrabon.delete',
            'kontrabon.acknowledge',
        ],
        'icon' => 'ReceiptText',
        'url' => 'finance/kontrabon',
        'child' => [],
    ],
    [
        'name' => 'post_dated_checks',
        'display_name' => 'Post-Dated Checks',
        'permissions' => [
            'post_dated_check',
            'post_dated_check.create',
            'post_dated_check.edit',
        ],
        'icon' => 'CalendarClock',
        'url' => 'finance/post-dated-checks',
        'child' => [],
    ],
];
