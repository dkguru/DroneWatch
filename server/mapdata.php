<?php
// SPDX-License-Identifier: CC-BY-ND-4.0
// Copyright (c) 2026 Kianna Angelo and Jesper Angelo <kj@angelo.net>
// https://github.com/dkguru/DroneWatch
// Version 1.3.1, last updated 2026-12-22
//
// Service 3: read-only data for the public map (map.php).
//
//   GET mapdata.php?bbox=WEST,SOUTH,EAST,NORTH&z=ZOOM
//
//   Zoomed out, or when many flights are in view:
//   {"ok": true, "mode": "clusters", "total": n,
//    "items": [[count, lat, lon, south, west, north, east], ...]}
//   Zoomed in close enough (z >= 12 and at most MAX_TRACKS flights in view):
//   {"ok": true, "mode": "tracks", "total": n,
//    "items": [{"id", "maker", "type", "start", "end", "n", "max_h", "path": [[lat, lon], ...]}, ...]}
//
// Only flight data goes out: the drone's Remote ID, maker, type, times and
// path. Never which station recorded it, never anything about accounts.
// Every answer is bounded: a fixed grid of clusters, or a capped number of
// tracks with a capped number of points each.

declare(strict_types=1);
require __DIR__ . '/lib.php';

const FLIGHT_GAP = 600;           // seconds without a position that end a flight
const REBUILD_EVERY = 120;        // seconds between rebuilds of the flight summary
const CELL_PX = 70;               // cluster grid cell, in screen pixels
const TRACK_ZOOM = 12;            // tracks are never sent further out than this
const MAX_TRACKS = 60;            // tracks in one answer
const MAX_TRACK_POINTS = 1500;    // points per track (longer ones are thinned)
const MAX_CELLS = 2000;           // clusters in one answer
const REQUESTS_PER_IP = 600;      // per 10 minutes (panning makes a request each move)

start_request('application/json', "default-src 'none'; frame-ancestors 'none'");
$ip = client_ip();

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    header('Allow: GET');
    fail(405, 'use GET');
}
if (!rate_ok('map', $ip, REQUESTS_PER_IP, 600)) {
    header('Retry-After: 300');
    fail(429, 'too many requests, try again in a few minutes');
}

// --- what is asked for -------------------------------------------------------
$z = filter_var($_GET['z'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 22]]);
$bb = is_string($_GET['bbox'] ?? null) ? explode(',', $_GET['bbox']) : [];
if ($z === false || count($bb) !== 4) fail(400, 'expected bbox=WEST,SOUTH,EAST,NORTH&z=ZOOM');
foreach ($bb as $i => $v) {
    if (!preg_match('/^-?\d{1,3}(\.\d{1,10})?$/D', $v)) fail(400, 'bad bbox');
    $bb[$i] = (float)$v;
}
[$w, $s, $e, $n] = $bb;
$w = max(-180.0, min(180.0, $w));
$e = max(-180.0, min(180.0, $e));
$s = max(-90.0, min(90.0, $s));
$n = max(-90.0, min(90.0, $n));
if ($w >= $e || $s >= $n) fail(400, 'bad bbox');

refresh_flights();
$db = db();

$q = $db->prepare('SELECT COUNT(*) FROM map_flights WHERE lat BETWEEN ? AND ? AND lon BETWEEN ? AND ?');
$q->execute([$s, $n, $w, $e]);
$total = (int)$q->fetchColumn();

// --- close in: the actual flight paths ----------------------------------------
if ($z >= TRACK_ZOOM && $total <= MAX_TRACKS) {
    // Every flight that crosses the view, not just those centred in it.
    $q = $db->prepare('SELECT id, uas_id, start_ts, end_ts, n, manufacturer, ua_type, max_height_m
        FROM map_flights
        WHERE lat_max >= ? AND lat_min <= ? AND lon_max >= ? AND lon_min <= ?
        ORDER BY start_ts DESC LIMIT ' . MAX_TRACKS);
    $q->execute([$s, $n, $w, $e]);
    $pts = $db->prepare('SELECT ts, AVG(lat), AVG(lon) FROM points
        WHERE uas_id = ? AND ts BETWEEN ? AND ? GROUP BY ts ORDER BY ts');
    $items = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $pts->execute([$f['uas_id'], $f['start_ts'], $f['end_ts']]);
        $rows = $pts->fetchAll(PDO::FETCH_NUM);
        $step = (int)ceil(count($rows) / MAX_TRACK_POINTS);
        $path = [];
        foreach ($rows as $i => $r) {
            if ($step > 1 && $i % $step !== 0 && $i !== count($rows) - 1) continue;
            $path[] = [round((float)$r[1], 6), round((float)$r[2], 6)];
        }
        $items[] = [
            'id' => $f['uas_id'], 'maker' => $f['manufacturer'], 'type' => $f['ua_type'],
            'start' => (int)$f['start_ts'], 'end' => (int)$f['end_ts'], 'n' => (int)$f['n'],
            'max_h' => $f['max_height_m'] === null ? null : round((float)$f['max_height_m']),
            'path' => $path,
        ];
    }
    echo json_encode(['ok' => true, 'mode' => 'tracks', 'total' => $total, 'items' => $items],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// --- further out: numbered clusters on a grid ----------------------------------
// A 256-pixel tile spans 360 / 2^z degrees of longitude.
$cell = 360 / (2 ** $z) * CELL_PX / 256;
$q = $db->prepare('SELECT COUNT(*), AVG(lat), AVG(lon), MIN(lat), MIN(lon), MAX(lat), MAX(lon)
    FROM map_flights
    WHERE lat BETWEEN ? AND ? AND lon BETWEEN ? AND ?
    GROUP BY CAST((lat + 90) / ? AS INTEGER), CAST((lon + 180) / ? AS INTEGER)
    LIMIT ' . MAX_CELLS);
$q->execute([$s, $n, $w, $e, $cell, $cell]);
$items = [];
foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) {
    $items[] = [(int)$r[0], round((float)$r[1], 5), round((float)$r[2], 5),
                round((float)$r[3], 5), round((float)$r[4], 5), round((float)$r[5], 5), round((float)$r[6], 5)];
}
echo json_encode(['ok' => true, 'mode' => 'clusters', 'total' => $total, 'items' => $items]);


/** Rebuild the flight summary from the points when it is a few minutes old. */
function refresh_flights(): void
{
    $db = db();
    $built = (int)$db->query("SELECT value FROM meta WHERE name = 'map_built'")->fetchColumn();
    if ($built > time() - REBUILD_EVERY) return;

    // One rebuild at a time; everyone else keeps using the current summary.
    $lock = @fopen(dirname(settings()['db_path']) . '/map-rebuild.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        if ($built > 0) return;
        if (!$lock || !flock($lock, LOCK_EX)) return;      // very first build: wait for it
    }
    try {
        $built = (int)$db->query("SELECT value FROM meta WHERE name = 'map_built'")->fetchColumn();
        if ($built > time() - REBUILD_EVERY) return;
        $db->beginTransaction();
        $db->exec('DELETE FROM map_flights');
        $db->exec('INSERT INTO map_flights
            (uas_id, start_ts, end_ts, n, lat, lon, lat_min, lat_max, lon_min, lon_max, manufacturer, ua_type, max_height_m)
            WITH p AS (
                SELECT uas_id, ts, lat, lon, manufacturer, ua_type, height_m,
                       CASE WHEN ts - LAG(ts) OVER (PARTITION BY uas_id ORDER BY ts) <= ' . FLIGHT_GAP . '
                            THEN 0 ELSE 1 END AS brk
                FROM points),
            f AS (
                SELECT *, SUM(brk) OVER (PARTITION BY uas_id ORDER BY ts ROWS UNBOUNDED PRECEDING) AS seg
                FROM p)
            SELECT uas_id, MIN(ts), MAX(ts), COUNT(DISTINCT ts),
                   (MIN(lat) + MAX(lat)) / 2, (MIN(lon) + MAX(lon)) / 2,
                   MIN(lat), MAX(lat), MIN(lon), MAX(lon),
                   MAX(manufacturer), MAX(ua_type), MAX(height_m)
            FROM f GROUP BY uas_id, seg');
        $db->prepare("INSERT INTO meta VALUES ('map_built', ?) ON CONFLICT(name) DO UPDATE SET value = excluded.value")
            ->execute([(string)time()]);
        $db->commit();
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
