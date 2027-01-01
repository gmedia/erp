<?php

/**
 * Izin register insiden data pribadi (#2282). Migrasi `add_personal_data_incident_permissions` membuat baris yang sama
 * untuk instalasi yang sudah berjalan. Tidak masuk paket izin bawaan: aksesnya diberikan satu per satu.
 */
return [
    [
        'name' => 'personal_data_incident',
        'display_name' => 'Personal Data Incidents',
        'child' => [
            ['name' => 'personal_data_incident.create', 'display_name' => 'Manage Personal Data Incidents', 'child' => []],
            ['name' => 'personal_data_incident.approve_close', 'display_name' => 'Approve Personal Data Incident Closure', 'child' => []],
        ],
    ],
];
