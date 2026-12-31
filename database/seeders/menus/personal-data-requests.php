<?php

/**
 * Menu permintaan data pribadi (#2263). Dimuat otomatis oleh MenuSeeder.
 */
return [
    [
        'name' => 'personal_data_requests',
        'display_name' => 'Personal Data Requests',
        'permissions' => ['personal_data_request', 'personal_data_request.process', 'personal_data_request.approve_deletion'],
        'icon' => 'FileLock2',
        'url' => 'personal-data-requests',
        'child' => [],
    ],
];
