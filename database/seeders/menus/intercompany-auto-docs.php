<?php

/**
 * Menu Dokumen Otomatis Antar Perusahaan (#2310). Dimuat otomatis oleh MenuSeeder melalui
 * `LoadsModularDefinitions`; izin memakai ulang `intercompany_transaction*` yang sudah ada.
 */
return [
    [
        'name' => 'intercompany_auto_docs',
        'display_name' => 'Intercompany Auto-Docs',
        'permissions' => [
            'intercompany_transaction',
            'intercompany_transaction.create',
            'intercompany_transaction.edit',
            'intercompany_transaction.delete',
        ],
        'icon' => 'ArrowLeftRight',
        'url' => 'intercompany-auto-docs',
        'child' => [],
    ],
];
