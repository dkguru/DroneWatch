<?php
// SPDX-License-Identifier: CC-BY-ND-4.0
// Copyright (c) 2026 Kianna Angelo and Jesper Angelo <kj@angelo.net>
// https://github.com/dkguru/DroneWatch
// Version 1.3.0, last updated 2026-12-18
//
// Shared code for the Drone Watch shared server: settings, database, keys,
// rate limits and the security checks every request goes through.
// Not a page: direct requests get a 404 (and .htaccess blocks it as well).

declare(strict_types=1);

const SERVER_VERSION = '1.3.0';

if (count(get_included_files()) === 1) { http_response_code(404); exit; }

// Never show PHP errors, file paths or SQL to a visitor; log them instead.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
umask(0077);                                // database files readable by the web server user only

function settings(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = __DIR__ . '/config.php';
        $cfg = (is_file($file) ? require $file : []) + [
            'db_path' => dirname(__DIR__, 2) . '/dronewatch-data/dronewatch-shared.db',
            'db_in_web_root_ok' => false,
            'site_name' => 'Drone Watch shared map',
            'require_https' => true,
            'client_ip_header' => '',
            'verify_email' => false,
            'mail_from' => '',
            'turnstile_site_key' => '',
            'turnstile_secret' => '',
            'registrations_per_ip_per_day' => 5,
            'registrations_per_day' => 100,
            'uploads_per_key_per_hour' => 120,
            'bad_keys_per_ip_per_hour' => 20,
            'max_points_per_upload' => 2000,
            'max_points_per_key_per_day' => 200000,
            'max_point_age_days' => 400,
        ];
    }
    return $cfg;
}

/** Stop with a plain error. JSON for the API, text for pages. */
function fail(int $code, string $message): never
{
    http_response_code($code);
    if (preg_grep('/^Content-Type: application\/json/i', headers_list())) {
        echo json_encode(['ok' => false, 'error' => $message]);
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo $message, "\n";
    }
    exit;
}

set_exception_handler(function (Throwable $e): void {
    error_log('dronewatch-shared: ' . get_class($e) . ': ' . $e->getMessage()
        . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (PHP_SAPI === 'cli') { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
    fail(500, 'internal error');
});

/** Headers that apply to every response, plus the HTTPS check. */
function start_request(string $contentType, string $csp): void
{
    header_remove('X-Powered-By');
    header("Content-Type: $contentType");
    header("Content-Security-Policy: $csp");
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');      // no-referrer makes browsers send "Origin: null" on form posts
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cache-Control: no-store');
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    } elseif (settings()['require_https'] && !is_local_request()) {
        // Never take keys or email addresses over plain HTTP.
        fail(403, 'HTTPS is required');
    }
    db();               // open (and check the location of) the database before any output
}

function is_https(): bool
{
    if (($_SERVER['HTTPS'] ?? '') !== '' && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    if ((string)($_SERVER['SERVER_PORT'] ?? '') === '443') return true;
    // Behind a TLS-terminating proxy (Cloudflare, a load balancer) that you named in client_ip_header
    return settings()['client_ip_header'] !== ''
        && strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function is_local_request(): bool
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return $ip === '127.0.0.1' || $ip === '::1';
}

function client_ip(): string
{
    $hdr = settings()['client_ip_header'];      // e.g. HTTP_CF_CONNECTING_IP behind Cloudflare
    if ($hdr !== '' && isset($_SERVER[$hdr])) {
        $ip = trim(explode(',', (string)$_SERVER[$hdr])[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    return (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

function db(): PDO
{
    static $db = null;
    if ($db) return $db;
    $cfg = settings();
    $path = $cfg['db_path'];
    $dir = dirname($path);
    // Refuse to keep the database where the web server could hand it out.
    $root = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '';
    $real = realpath($dir) ?: $dir;
    if (PHP_SAPI !== 'cli' && $root !== '' && !$cfg['db_in_web_root_ok']
        && str_starts_with($real . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException("db_path ($path) is inside the web root; move it or set db_in_web_root_ok");
    }
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $db = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('PRAGMA trusted_schema = OFF');
    $db->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS accounts (
            id          INTEGER PRIMARY KEY,
            email       TEXT NOT NULL UNIQUE COLLATE NOCASE,
            station     TEXT NOT NULL DEFAULT '',
            key_hash    TEXT NOT NULL UNIQUE,      -- HMAC-SHA256 of the API key; the key itself is never stored
            created     INTEGER NOT NULL,          -- unix time
            created_ip  TEXT,
            last_upload INTEGER,
            points      INTEGER NOT NULL DEFAULT 0,
            disabled    INTEGER NOT NULL DEFAULT 0
        );
        -- One row per drone position. Only what the drone itself broadcasts about
        -- its flight: never the operator / takeoff location, the operator ID, the
        -- free-text self ID, or anything about the receiving station's home.
        CREATE TABLE IF NOT EXISTS points (
            id           INTEGER PRIMARY KEY,
            account_id   INTEGER NOT NULL REFERENCES accounts(id),
            uas_id       TEXT NOT NULL,            -- Remote ID serial or session ID
            id_type      TEXT,
            manufacturer TEXT,
            ua_type      TEXT,
            ts           INTEGER NOT NULL,         -- unix time (UTC) of the position
            lat          REAL NOT NULL,
            lon          REAL NOT NULL,
            alt_m        REAL,                     -- geodetic altitude
            height_m     REAL,                     -- height above takeoff / ground
            speed_ms     REAL,
            heading      REAL,
            received     INTEGER NOT NULL,         -- unix time the server got it
            UNIQUE (account_id, uas_id, ts)        -- makes retried uploads harmless
        );
        CREATE INDEX IF NOT EXISTS points_drone ON points (uas_id, ts);
        CREATE INDEX IF NOT EXISTS points_time  ON points (ts);
        CREATE TABLE IF NOT EXISTS hits (
            kind TEXT NOT NULL, who TEXT NOT NULL, ts INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS hits_who ON hits (kind, who, ts);
        CREATE TABLE IF NOT EXISTS quota (
            account_id INTEGER NOT NULL, day TEXT NOT NULL, points INTEGER NOT NULL,
            PRIMARY KEY (account_id, day)
        );
        CREATE TABLE IF NOT EXISTS meta (name TEXT PRIMARY KEY, value TEXT NOT NULL);
        -- Summary of each flight for the public map, rebuilt from points by
        -- mapdata.php every few minutes. A flight is one drone's positions with
        -- no gap longer than 10 minutes. Nothing here says which station saw it.
        CREATE TABLE IF NOT EXISTS map_flights (
            id           INTEGER PRIMARY KEY,
            uas_id       TEXT NOT NULL,
            start_ts     INTEGER NOT NULL,
            end_ts       INTEGER NOT NULL,
            n            INTEGER NOT NULL,
            lat          REAL NOT NULL,            -- middle of the flight, for the marker
            lon          REAL NOT NULL,
            lat_min REAL NOT NULL, lat_max REAL NOT NULL,
            lon_min REAL NOT NULL, lon_max REAL NOT NULL,
            manufacturer TEXT,
            ua_type      TEXT,
            max_height_m REAL
        );
        CREATE INDEX IF NOT EXISTS map_flights_pos ON map_flights (lat, lon);
        SQL);
    @chmod($path, 0600);
    return $db;
}

/** Random secret made on first use and kept in the database (form tokens, key hashing). */
function server_secret(): string
{
    static $s = null;
    if ($s !== null) return $s;
    db()->prepare("INSERT OR IGNORE INTO meta VALUES ('secret', ?)")->execute([bin2hex(random_bytes(32))]);
    return $s = (string)db()->query("SELECT value FROM meta WHERE name = 'secret'")->fetchColumn();
}

/** Count an event and say whether it is within the limit for the window. */
function rate_ok(string $kind, string $who, int $limit, int $window, bool $count = true): bool
{
    $db = db();
    $now = time();
    if (random_int(1, 50) === 1) {
        $db->prepare('DELETE FROM hits WHERE ts < ?')->execute([$now - 86400]);
    }
    $q = $db->prepare('SELECT COUNT(*) FROM hits WHERE kind = ? AND who = ? AND ts >= ?');
    $q->execute([$kind, $who, $now - $window]);
    $seen = (int)$q->fetchColumn();
    $q->closeCursor();          // an open read would make the INSERT fail at once ("database is locked") when another request writes
    if ($seen >= $limit) return false;
    if ($count) $db->prepare('INSERT INTO hits VALUES (?,?,?)')->execute([$kind, $who, $now]);
    return true;
}

function count_hit(string $kind, string $who): void
{
    db()->prepare('INSERT INTO hits VALUES (?,?,?)')->execute([$kind, $who, time()]);
}

function new_api_key(): string
{
    return 'dw_' . bin2hex(random_bytes(20));      // 160 random bits
}

/** Keyed hash: a copy of the database alone is not enough to check guessed keys. */
function key_hash(string $key): string
{
    return hash_hmac('sha256', $key, server_secret());
}

/** Signed form token: proves the form came from this site and was not filled in too fast. */
function form_token(): string
{
    $t = (string)time();
    $n = bin2hex(random_bytes(8));
    return "$t.$n." . hash_hmac('sha256', "form|$t|$n", server_secret());
}

function form_token_ok(string $tok): bool
{
    if (!preg_match('/^(\d{10})\.([0-9a-f]{16})\.([0-9a-f]{64})$/', $tok, $m)) return false;
    if (!hash_equals(hash_hmac('sha256', "form|$m[1]|$m[2]", server_secret()), $m[3])) return false;
    $age = time() - (int)$m[1];
    return $age >= 3 && $age <= 3600;          // a person takes more than 3 s; tokens expire after 1 h
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
