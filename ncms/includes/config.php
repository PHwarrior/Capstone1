<?php
/**
 * GLC-NCMS settings. Defaults match a fresh XAMPP install (MySQL user "root", empty password).
 * Change them here if your MySQL setup is different.
 */
return [
    'app_name'   => 'Golden Link College Non-Compliance Monitoring System',
    'short_name' => 'GLC-NCMS',
    'timezone'   => 'Asia/Manila',
    'debug'      => false,          // true shows PHP errors on screen (development only)

    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3307,
        'name'    => 'ncms_glc',
        'user'    => 'root',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],

    // Email. XAMPP has no mail server by default, so this is OFF: notifications are still
    // saved (students read them inside the system; staff see them in the Email log).
    // See README.md, "Turning on real emails", to switch this on.
    'mail' => [
        'enabled'   => false,
        'from'      => 'guidance@example.edu.ph',
        'from_name' => 'GLC Guidance Office',
    ],

    'case_prefix'            => 'GLC',
    'upload_max_bytes'       => 5 * 1024 * 1024,
    'per_page'               => 15,
    'session_name'           => 'glc_ncms',
    'deadline_check_minutes' => 5,   // how often overdue sanctions are auto-checked while staff use the system
];
