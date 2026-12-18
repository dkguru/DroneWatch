<?php
// SPDX-License-Identifier: CC-BY-ND-4.0
// Copyright (c) 2026 Kianna Angelo and Jesper Angelo <kj@angelo.net>
// https://github.com/dkguru/DroneWatch
// Version 1.2.0, last updated 2026-12-18
//
// Service 2: the upload API. Drone Watch scanners POST drone positions here.
//
//   POST upload.php
//   Authorization: Bearer dw_...        (or X-Api-Key: dw_...)
//   Content-Type: application/json
//   {"client": "drone_watch/1.2.0",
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

require __DIR__ . '/lib.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function reply(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

function num($v, float $min, float $max): ?float
{
    if (!is_int($v) && !is_float($v)) return null;
    $v = (float)$v;
    return is_finite($v) && $v >= $min && $v <= $max ? $v : null;
}

function text($v, int $max = 40): ?string
{
    return is_string($v) && preg_match('/^[^\x00-\x1f\x7f]{1,' . $max . '}$/u', $v) ? $v : null;
}

$cfg = settings();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    reply(405, ['ok' => false, 'error' => 'use POST']);
}

// --- who is uploading -------------------------------------------------------
$key = $_SERVER['HTTP_X_API_KEY'] ?? '';
if ($key === '' && preg_match('/^Bearer\s+(\S+)$/', $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '', $m)) {
    $key = $m[1];
}
if (!preg_match('/^dw_[0-9a-f]{40}$/', $key)) {
    reply(401, ['ok' => false, 'error' => 'missing or malformed API key']);
}
$q = db()->prepare('SELECT id, station, disabled FROM accounts WHERE key_hash = ?');
$q->execute([key_hash($key)]);
$acct = $q->fetch(PDO::FETCH_ASSOC);
if (!$acct) reply(401, ['ok' => false, 'error' => 'unknown API key']);
if ($acct['disabled']) reply(403, ['ok' => false, 'error' => 'this key has been disabled']);
if (!rate_ok('upload', (string)$acct['id'], (int)$cfg['uploads_per_key_per_hour'], 3600)) {
    header('Retry-After: 600');
    reply(429, ['ok' => false, 'error' => 'too many uploads, try again later']);
}

// --- what was sent ----------------------------------------------------------
$raw = file_get_contents('php://input', false, null, 0, 4 * 1024 * 1024 + 1);
if (strlen($raw) > 4 * 1024 * 1024) reply(413, ['ok' => false, 'error' => 'upload too large']);
$data = json_decode($raw, true);
if (!is_array($data) || !isset($data['points']) || !is_array($data['points']) || !array_is_list($data['points'])) {
    reply(400, ['ok' => false, 'error' => 'expected JSON {"points": [...]}']);
}
if (count($data['points']) > $cfg['max_points_per_upload']) {
    reply(413, ['ok' => false, 'error' => 'at most ' . $cfg['max_points_per_upload'] . ' points per upload']);
}

// --- store ------------------------------------------------------------------
$now = time();
$earliest = gmmktime(0, 0, 0, 1, 1, 2024);       // Remote ID rules started in 2023-24
$ins = db()->prepare('INSERT OR IGNORE INTO points
    (account_id, uas_id, id_type, manufacturer, ua_type, ts, lat, lon, alt_m, height_m, speed_ms, heading, received)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
$accepted = $dupes = $rejected = 0;

db()->beginTransaction();
foreach ($data['points'] as $p) {
    if (!is_array($p)) { $rejected++; continue; }
    $id = is_string($p['id'] ?? null) && preg_match('/^[A-Za-z0-9 :._-]{1,40}$/', $p['id']) ? $p['id'] : null;
    $ts = is_string($p['t'] ?? null) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?Z$/', $p['t'])
        ? strtotime($p['t']) : false;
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
if ($accepted) {
    db()->prepare('UPDATE accounts SET last_upload = ?, points = points + ? WHERE id = ?')
        ->execute([$now, $accepted, $acct['id']]);
}
db()->commit();

reply(200, ['ok' => true, 'station' => $acct['station'], 'accepted' => $accepted,
            'duplicates' => $dupes, 'rejected' => $rejected]);
