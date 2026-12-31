<?php

/**
 * Izin permintaan data pribadi (#2263). Migrasi `add_personal_data_request_permissions` membuat baris yang sama untuk
 * instalasi yang sudah berjalan. Tidak masuk paket izin bawaan: aksesnya diberikan satu per satu.
 */
return [
    [
        'name' => 'personal_data_request',
        'display_name' => 'Personal Data Requests',
        'child' => [
            ['name' => 'personal_data_request.process', 'display_name' => 'Process Personal Data Requests', 'child' => []],
            ['name' => 'personal_data_request.approve_deletion', 'display_name' => 'Approve and Execute Personal Data Deletion', 'child' => []],
        ],
    ],
];
