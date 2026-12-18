<?php

/**
 * Menu buku akuntansi paralel (T9A-PR3, #1693).
 * Dimuat otomatis oleh MenuSeeder melalui `LoadsModularDefinitions`; izin `accounting_book*`
 * sudah dibuat oleh migrasi/seeder PR1 (#1673).
 */
return [
    [
        'name' => 'accounting-books',
        'display_name' => 'Accounting Books',
        'permissions' => [
            'accounting_book',
            'accounting_book.create',
            'accounting_book.edit',
            'accounting_book.delete',
        ],
        'icon' => 'BookOpen',
        'url' => '/accounting-books',
        'child' => [],
    ],
];
