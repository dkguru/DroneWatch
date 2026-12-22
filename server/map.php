<?php
// SPDX-License-Identifier: CC-BY-ND-4.0
// Copyright (c) 2026 Kianna Angelo and Jesper Angelo <kj@angelo.net>
// https://github.com/dkguru/DroneWatch
// Version 1.3.1, last updated 2026-12-22
//
// The public map of every flight the stations have shared. Numbered clusters
// when zoomed out, split as you zoom in, and the flight paths close up.
// The page itself has no data in it; map.js loads it from mapdata.php.

declare(strict_types=1);
require __DIR__ . '/lib.php';

$cfg = settings();
/** Address of a static file, changed whenever the file is, so a day of caching never serves an old copy. */
function asset(string $f): string
{
    return h($f . '?v=' . (@filemtime(__DIR__ . "/$f") ?: 0));
}
start_request('text/html; charset=utf-8',
    "default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; "
    . "img-src 'self' data: https://tile.openstreetmap.org; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
header('Cache-Control: public, max-age=300');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($cfg['site_name']) ?></title>
<link rel="stylesheet" href="<?= asset('static/leaflet/leaflet.css') ?>">
<link rel="stylesheet" href="<?= asset('static/map.css') ?>">
</head>
<body>
<header>
  <h1><?= h($cfg['site_name']) ?></h1>
  <span id="status">Loading…</span>
  <a href="register.php">Share your station's flights</a>
</header>
<div id="map"></div>
<noscript><p class="noscript">The map needs JavaScript.</p></noscript>
<script src="<?= asset('static/leaflet/leaflet.js') ?>"></script>
<script src="<?= asset('static/map.js') ?>"></script>
</body>
</html>
