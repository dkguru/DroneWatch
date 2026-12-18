<?php
// SPDX-License-Identifier: CC-BY-ND-4.0
// Copyright (c) 2026 Kianna Angelo and Jesper Angelo <kj@angelo.net>
// https://github.com/dkguru/DroneWatch
// Version 1.2.0, last updated 2026-12-18
//
// Shared code for the Drone Watch shared server: settings, database, keys.
// Not a page: the .htaccess next to it blocks direct requests.

const SERVER_VERSION = '1.2.0';

if (count(get_included_files()) === 1) { http_response_code(404); exit; }

function settings(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = __DIR__ . '/config.php';
        $cfg = (is_file($file) ? require $file : []) + [
            'db_path' => __DIR__ . '/data/dronewatch-shared.db',
            'site_name' => 'Drone Watch shared map',
            'verify_email' => false,
            'mail_from' => '',
            'registrations_per_ip_per_day' => 5,
            'uploads_per_key_per_hour' => 120,
            'max_points_per_upload' => 2000,
        ];
    }
    return $cfg;
}

function db(): PDO
{
    static $db = null;
    if ($db) return $db;
    $path = settings()['db_path'];
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
    $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS accounts (
            id          INTEGER PRIMARY KEY,
            email       TEXT NOT NULL UNIQUE COLLATE NOCASE,
            station     TEXT NOT NULL DEFAULT '',
            key_hash    TEXT NOT NULL UNIQUE,      -- sha256 of the API key; the key itself is never stored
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
        SQL);
    return $db;
}

/** Count an event and say whether it is within the limit for the window. */
function rate_ok(string $kind, string $who, int $limit, int $window): bool
{
    $db = db();
    $now = time();
    $db->prepare('DELETE FROM hits WHERE ts < ?')->execute([$now - 86400]);
    $q = $db->prepare('SELECT COUNT(*) FROM hits WHERE kind = ? AND who = ? AND ts >= ?');
    $q->execute([$kind, $who, $now - $window]);
    if ((int)$q->fetchColumn() >= $limit) return false;
    $db->prepare('INSERT INTO hits VALUES (?,?,?)')->execute([$kind, $who, $now]);
    return true;
}

function new_api_key(): string
{
    return 'dw_' . bin2hex(random_bytes(20));      // 160 random bits
}

function key_hash(string $key): string
{
    return hash('sha256', $key);
}

function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}
