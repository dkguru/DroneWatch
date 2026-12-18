<?php
if (count(get_included_files()) === 1) { http_response_code(404); exit; }
// SPDX-License-Identifier: CC-BY-ND-4.0
// Drone Watch shared server settings. Copy to config.php and edit.
// config.php is read by register.php, upload.php and admin.php.
return [
    // SQLite database file. It MUST be outside the web root, so the web server
    // can never hand it out. The default is two folders up from this one, e.g.
    // /home/you/dronewatch-data/ when the code is in /home/you/public_html/dronewatch/.
    // The folder must be writable by PHP. The pages refuse to run if the file is
    // inside the web root, unless you set db_in_web_root_ok (only safe on Apache
    // with the .htaccess files in place).
    'db_path' => dirname(__DIR__, 2) . '/dronewatch-data/dronewatch-shared.db',
    'db_in_web_root_ok' => false,

    // Name shown on the registration page and in key emails.
    'site_name' => 'Drone Watch shared map',

    // Refuse plain HTTP (keys and email addresses would travel unencrypted).
    // Only requests from the server itself (127.0.0.1) are allowed without it.
    'require_https' => true,

    // Behind Cloudflare or another proxy, every request seems to come from the
    // proxy. Name the header that carries the real visitor address, e.g.
    // 'HTTP_CF_CONNECTING_IP' for Cloudflare. Leave empty when not behind a
    // proxy: a visitor could otherwise fake their address with that header.
    'client_ip_header' => '',

    // false: the new API key is shown on the page right after registering.
    // true:  the key is emailed instead (proves the address is real, and the
    //        page never reveals whether an address is registered). Needs a host
    //        where PHP mail() works, and 'mail_from' below.
    'verify_email' => false,
    'mail_from' => 'Drone Watch <noreply@example.com>',

    // Optional "are you a person" check on the registration page with
    // Cloudflare Turnstile (free). Get both keys at dash.cloudflare.com > Turnstile.
    'turnstile_site_key' => '',
    'turnstile_secret' => '',

    // Abuse limits
    'registrations_per_ip_per_day' => 5,
    'registrations_per_day' => 100,          // all addresses together
    'uploads_per_key_per_hour' => 120,
    'bad_keys_per_ip_per_hour' => 20,        // then that address is locked out for an hour
    'max_points_per_upload' => 2000,
    'max_points_per_key_per_day' => 200000,  // about 40 MB a day per station at most
    'max_point_age_days' => 400,             // older positions are refused

    // Tailscale logins (e.g. 'you@example.com') allowed on manage.php, the web
    // admin that is only reachable through "tailscale serve". Empty: page is off.
    'admin_logins' => [],
];
