<?php
// SPDX-License-Identifier: CC-BY-ND-4.0
// Copyright (c) 2026 Kianna Angelo and Jesper Angelo <kj@angelo.net>
// https://github.com/dkguru/DroneWatch
// Version 1.3.1, last updated 2026-12-22
//
// Service 2: the upload API. Drone Watch scanners POST drone positions here.
//
//   POST upload.php
//   Authorization: Bearer dw_...        (or X-Api-Key: dw_...)
//   Content-Type: application/json
//   {"client": "drone_watch/1.3.0",
//    "points": [{"t": "2026-12-18T04:31:07Z", "id": "1581F5FKD229400B1N6A",
//                "id_type": "Serial number", "maker": "DJI", "ua_type": "Multirotor",
//                "lat": 45.41012, "lon": -122.70031, "alt": 142.5, "h": 61.0,
//                "spd": 4.2, "hdg": 270}]}
//
//   200 {"ok": true, "station": "...", "accepted": 1, "duplicates": 0, "rejected": 0}
//   An empty "points" list just checks the key (drone_watch.py --test-share).
//
// Fields other than these are ignored, so operator locations are never stored
// even if a client sends them.

declare(strict_types=1);
require __DIR__ . '/lib.php';

const MAX_BODY = 4 * 1024 * 1024;

start_request('application/json', "default-src 'none'; frame-ancestors 'none'");
$cfg = settings();
$ip = client_ip();

function num(mixed $v, float $min, float $max): ?float
{
    if (!is_int($v) && !is_float($v)) return null;
    $v = (float)$v;
    return is_finite($v) && $v >= $min && $v <= $max ? $v : null;
}

function text(mixed $v, int $max = 40): ?string
{
    return is_string($v) && strlen($v) <= 4 * $max
        && preg_match('/^[^\p{C}<>]{1,' . $max . '}$/u', $v) ? $v : null;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    fail(405, 'use POST');
}
if (!preg_match('#^application/json\s*(;\s*charset=utf-8)?$#i', (string)($_SERVER['CONTENT_TYPE'] ?? ''))) {
    fail(415, 'send Content-Type: application/json');
}
if (isset($_GET['key']) || isset($_GET['api_key'])) {
    fail(400, 'send the key in a header, never in the address');
}

// --- who is uploading -------------------------------------------------------
// Addresses that keep sending wrong keys are shut out for an hour.
if (!rate_ok('badkey', $ip, (int)$cfg['bad_keys_per_ip_per_hour'], 3600, false)) {
    header('Retry-After: 3600');
    fail(429, 'too many failed attempts, try again later');
}
$key = (string)($_SERVER['HTTP_X_API_KEY'] ?? '');
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if ($key === '' && preg_match('/^Bearer\s+(\S+)$/', $auth, $m)) {
    $key = $m[1];
}
if (!preg_match('/^dw_[0-9a-f]{40}$/D', $key)) {
    count_hit('badkey', $ip);
    fail(401, 'missing or malformed API key');
}
$q = db()->prepare('SELECT id, station, disabled FROM accounts WHERE key_hash = ?');
$q->execute([key_hash($key)]);
$acct = $q->fetch(PDO::FETCH_ASSOC);
$q->closeCursor();
if (!$acct) {
    count_hit('badkey', $ip);
    fail(401, 'unknown API key');
}
if ($acct['disabled']) fail(403, 'this key has been disabled');
if (!rate_ok('upload', (string)$acct['id'], (int)$cfg['uploads_per_key_per_hour'], 3600)) {
    header('Retry-After: 600');
    fail(429, 'too many uploads, try again later');
}

// --- what was sent ----------------------------------------------------------
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_BODY) fail(413, 'upload too large');
$raw = (string)file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
if (strlen($raw) > MAX_BODY) fail(413, 'upload too large');
try {
    $data = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);     // {"points": [{...}]} is 3 levels deep
} catch (JsonException) {
    fail(400, 'body is not valid JSON');
}
if (!is_array($data) || !isset($data['points']) || !is_array($data['points']) || !array_is_list($data['points'])) {
    fail(400, 'expected JSON {"points": [...]}');
}
$n = count($data['points']);
if ($n > $cfg['max_points_per_upload']) {
    fail(413, 'at most ' . $cfg['max_points_per_upload'] . ' points per upload');
}

// Daily cap per station, so one key cannot fill the disk.
$day = gmdate('Y-m-d');
$q = db()->prepare('SELECT points FROM quota WHERE account_id = ? AND day = ?');
$q->execute([$acct['id'], $day]);
$used = (int)$q->fetchColumn();
$q->closeCursor();
if ($used + $n > $cfg['max_points_per_key_per_day']) {
    header('Retry-After: 3600');
    fail(429, 'daily upload limit for this station reached');
}

// --- store ------------------------------------------------------------------
$now = time();
$earliest = max(gmmktime(0, 0, 0, 1, 1, 2023), $now - 86400 * (int)$cfg['max_point_age_days']);
$ins = db()->prepare('INSERT OR IGNORE INTO points
    (account_id, uas_id, id_type, manufacturer, ua_type, ts, lat, lon, alt_m, height_m, speed_ms, heading, received)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
$accepted = $dupes = $rejected = 0;

db()->beginTransaction();
foreach ($data['points'] as $p) {
    if (!is_array($p)) { $rejected++; continue; }
    $id = $p['id'] ?? null;
    $id = is_string($id) && preg_match('/^[A-Za-z0-9 :._-]{1,40}$/D', $id) ? $id : null;
    $t = $p['t'] ?? null;
    $ts = false;
    if (is_string($t) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d{1,6})?Z$/D', $t)) {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', substr($t, 0, 19), new DateTimeZone('UTC'));
        $ts = $dt && $dt->format('Y-m-d\TH:i:s') === substr($t, 0, 19) ? $dt->getTimestamp() : false;
    }
    $lat = num($p['lat'] ?? null, -90, 90);
    $lon = num($p['lon'] ?? null, -180, 180);
    if ($id === null || $ts === false || $ts < $earliest || $ts > $now + 600
        || $lat === null || $lon === null || ($lat == 0 && $lon == 0)) {
        $rejected++;
        continue;
    }
    $ins->execute([
        $acct['id'], $id, text($p['id_type'] ?? null), text($p['maker'] ?? null), text($p['ua_type'] ?? null),
        $ts, round($lat, 7), round($lon, 7),
        num($p['alt'] ?? null, -1000, 32000), num($p['h'] ?? null, -1000, 32000),
        num($p['spd'] ?? null, 0, 300), num($p['hdg'] ?? null, 0, 360), $now,
    ]);
    $ins->rowCount() ? $accepted++ : $dupes++;
}
db()->prepare('INSERT INTO quota VALUES (?,?,?) ON CONFLICT(account_id, day) DO UPDATE SET points = points + excluded.points')
    ->execute([$acct['id'], $day, $n]);
db()->prepare('DELETE FROM quota WHERE day < ?')->execute([gmdate('Y-m-d', $now - 86400 * 2)]);
if ($accepted) {
    db()->prepare('UPDATE accounts SET last_upload = ?, points = points + ? WHERE id = ?')
        ->execute([$now, $accepted, $acct['id']]);
}
db()->commit();

echo json_encode(['ok' => true, 'station' => $acct['station'], 'accepted' => $accepted,
                  'duplicates' => $dupes, 'rejected' => $rejected], JSON_UNESCAPED_SLASHES);
