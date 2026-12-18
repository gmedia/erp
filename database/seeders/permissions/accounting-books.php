<?php

/**
 * Izin modul buku akuntansi (T9A-PR1, #1673).
 * Dimuat otomatis oleh PermissionSeeder melalui `LoadsModularDefinitions`; migrasi
 * `add_accounting_books_permissions` melakukan `updateOrCreate` yang sama agar instalasi
 * lama tanpa seeder tetap memiliki izin ini.
 */
return [
    [
        'name' => 'accounting_book',
        'display_name' => 'Accounting Book',
        'child' => [
            ['name' => 'accounting_book.create', 'display_name' => 'Create Accounting Book', 'child' => []],
            ['name' => 'accounting_book.edit', 'display_name' => 'Edit Accounting Book', 'child' => []],
            ['name' => 'accounting_book.delete', 'display_name' => 'Delete Accounting Book', 'child' => []],
        ],
    ],
];
