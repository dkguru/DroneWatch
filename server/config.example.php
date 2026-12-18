<?php
// SPDX-License-Identifier: CC-BY-ND-4.0
// Drone Watch shared server settings. Copy to config.php and edit.
// config.php is read by register.php, upload.php and admin.php.
return [
    // SQLite database file. Best outside the web root; the folder must be
    // writable by the web server (SQLite also writes a -wal file next to it).
    'db_path' => __DIR__ . '/data/dronewatch-shared.db',

    // Name shown on the registration page and in key emails.
    'site_name' => 'Drone Watch shared map',

    // false: the new API key is shown on the page right after registering.
    // true:  the key is emailed instead (proves the address is real). Needs a
    //        host where PHP mail() works, and 'mail_from' below.
    'verify_email' => false,
    'mail_from' => 'Drone Watch <noreply@example.com>',

    // Abuse limits
    'registrations_per_ip_per_day' => 5,
    'uploads_per_key_per_hour' => 120,
    'max_points_per_upload' => 2000,
];
