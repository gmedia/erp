<?php

return [

    'structure_check' => [
        'expected_headers' => [
            'employee_id',
            'name',
            'email',
            'phone',
            'department',
            'position',
            'branch',
            'company',
            'salary',
            'hire_date',
            'employment_status',
            'termination_date',
        ],

        'required_headers' => [
            'employee_id',
            'name',
            'email',
            'department',
            'position',
            'branch',
            'hire_date',
            'employment_status',
        ],

        'optional_headers' => [
            'phone',
            'company',
            'salary',
            'termination_date',
        ],

        'max_bytes' => (int) env('EMPLOYEE_IMPORT_STRUCTURE_CHECK_MAX_BYTES', 10485760),
        'max_rows' => (int) env('EMPLOYEE_IMPORT_STRUCTURE_CHECK_MAX_ROWS', 50000),
        'max_columns' => (int) env('EMPLOYEE_IMPORT_STRUCTURE_CHECK_MAX_COLUMNS', 64),
        'max_issues' => (int) env('EMPLOYEE_IMPORT_STRUCTURE_CHECK_MAX_ISSUES', 200),
        'temp_dir' => env('EMPLOYEE_IMPORT_STRUCTURE_CHECK_TEMP_DIR'),
    ],

];
