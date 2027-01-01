<?php

/**
 * Izin Ukuran Kinerja Tetapan Manajemen (UKTM / MPM) PSAK 118 (#2287).
 * Migrasi `add_management_performance_measure_permissions` membuat baris yang sama untuk instalasi yang sudah berjalan.
 * Tidak diberikan otomatis ke paket izin bawaan.
 */
return [
    [
        'name' => 'management_performance_measure',
        'display_name' => 'Management Performance Measures',
        'child' => [
            ['name' => 'management_performance_measure.create', 'display_name' => 'Create Management Performance Measures', 'child' => []],
            ['name' => 'management_performance_measure.edit', 'display_name' => 'Edit Management Performance Measures', 'child' => []],
            ['name' => 'management_performance_measure.delete', 'display_name' => 'Delete Management Performance Measures', 'child' => []],
        ],
    ],
];
