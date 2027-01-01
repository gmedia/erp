<?php

/**
 * Menu register insiden data pribadi (#2282). Dimuat otomatis oleh MenuSeeder pada tingkat yang sama dengan
 * `personal_data_requests`.
 */
return [
    [
        'name' => 'personal_data_incidents',
        'display_name' => 'Personal Data Incidents',
        'permissions' => ['personal_data_incident', 'personal_data_incident.create', 'personal_data_incident.approve_close'],
        'icon' => 'ShieldAlert',
        'url' => 'personal-data-incidents',
        'child' => [],
    ],
];
